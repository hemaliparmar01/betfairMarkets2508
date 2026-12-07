#!/usr/bin/env python3
"""Lift confirmed memory.high throttling without changing hard limits or application data."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time

PRIMARY_UNITS = ('bfmarkets-production-betfair.service', 'bfmarkets-ingestion.slice')
SPORTS = ('football', 'tennis', 'basketball', 'cricket', 'icehockey', 'americanfootball', 'baseball', 'horseracing', 'greyhounds')
UNITS = (*PRIMARY_UNITS, 'bfmarkets-production-sports-api-pro.service',
         *('bfmarkets-production-realtime@' + sport + '.service' for sport in SPORTS),
         'bfmarkets-production-queue-ingest-horseracing.service',
         *('bfmarkets-production-queue-sports-' + name + '.service' for name in ('statistics', 'recovery', 'timeline', 'sync-live', 'sync-prematch')))
ROOT = Path('/sys/fs/cgroup')


def command(args):
    return subprocess.run(args, check=True, capture_output=True, text=True, timeout=30).stdout


def fields(text):
    return {name: int(value) for name, value in (line.split() for line in text.splitlines())}


def page_aligned_limit(value, page_size):
    if page_size <= 0 or page_size & (page_size - 1):
        raise ValueError('Expected a power-of-two memory page size')
    return value // page_size * page_size


def plan(snapshot, available, page_size=4096):
    changes = {}
    for unit, item in snapshot.items():
        high, maximum, current = item['high'], item['max'], item['current']
        if maximum <= 0 or maximum > 16 * 1024**3:
            raise RuntimeError('Expected a finite sports memory hard limit')
        if high <= 0 or high >= maximum:
            continue
        pressured = item.get('local_events', item['events']).get('high', 0) > 0 and current >= high * .95
        target = page_aligned_limit(maximum * 9 // 10, page_size)
        if pressured and target > high:
            changes[unit] = target
    extra = sum(max(0, changes.get(unit, item['high']) - item['high']) for unit, item in snapshot.items())
    if changes and available < extra + 4 * 1024**3:
        raise RuntimeError('Insufficient host memory headroom; limits unchanged')
    return changes


def snapshot():
    result = {}
    for unit in UNITS:
        try:
            group = command(['systemctl', 'show', unit, '-p', 'ControlGroup', '--value']).strip()
        except subprocess.CalledProcessError:
            if unit not in PRIMARY_UNITS:
                continue
            raise
        if not group and unit not in PRIMARY_UNITS:
            continue
        if not group.startswith('/bfmarkets.slice/') or '..' in group.split('/'):
            raise RuntimeError('Unexpected sports cgroup: ' + group)
        path = ROOT / group.lstrip('/')
        if not (path / 'memory.high').exists() and unit not in PRIMARY_UNITS:
            continue
        high = (path / 'memory.high').read_text().strip()
        maximum = (path / 'memory.max').read_text().strip()
        if high == 'max' or maximum == 'max':
            raise RuntimeError('Expected existing finite sports memory limits')
        result[unit] = {'current': int((path / 'memory.current').read_text()), 'high': int(high), 'max': int(maximum),
                        'events': fields((path / 'memory.events').read_text()),
                        'local_events': fields((path / 'memory.events.local').read_text()) if (path / 'memory.events.local').exists() else fields((path / 'memory.events').read_text()),
                        'pressure': (path / 'memory.pressure').read_text().strip()}
    return result


def atomic(path, data):
    path.parent.mkdir(parents=True, exist_ok=True)
    if path.is_symlink() or path.parent.is_symlink():
        raise RuntimeError('Unexpected systemd symlink')
    fd, name = tempfile.mkstemp(prefix='.bf-headroom-', dir=path.parent)
    try:
        with os.fdopen(fd, 'w') as stream:
            stream.write(data)
            stream.flush()
            os.fsync(stream.fileno())
        os.chown(name, 0, 0)
        os.chmod(name, 0o644)
        os.replace(name, path)
    finally:
        if os.path.exists(name):
            os.unlink(name)


def application_health():
    code = r"""<?php
chdir('/www/wwwroot/bfmarketsanalytics.com');
require 'vendor/autoload.php';
$app = require 'bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$health = [];
$visible = 0;
$total = 0;
$index = getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
foreach ($index['matches'] ?? [] as $match) {
    $start = (int) ($match['timestamp'] ?? 0);
    if (($match['result_status'] ?? '') !== 'Prematch' || $start <= time() || $start > time() + 172800) { continue; }
    foreach ($match['_market_activity_books'] ?? [] as $book) {
        $total++;
        if (App\Services\MarketActivityLiquidity::visibleSummary($book, $health)) { $visible++; }
    }
}
$last = Illuminate\Support\Facades\Cache::store('redis')->get('Betfair:processing:football');
echo json_encode(['feed' => racingFeedHealth('prematch'), 'visible_books' => $visible, 'total_books' => $total,
'football_input_age' => $last ? round(microtime(true) - $last['received_at'], 1) : null], JSON_THROW_ON_ERROR);
"""
    result = subprocess.run(['runuser', '-u', 'www', '--', '/www/server/php/83/bin/php',
                             '-c', '/etc/php/8.3/cli-custom/php.ini'], input=code, capture_output=True,
                            text=True, timeout=30)
    if result.returncode:
        return {'read_only_health_probe_failed': True, 'exit_code': result.returncode}
    return json.loads(result.stdout)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--apply', action='store_true')
    parser.add_argument('--no-observe', action='store_true')
    args = parser.parse_args()
    if os.geteuid() != 0:
        raise RuntimeError('sudo required to inspect and repair sports cgroups')
    before = snapshot()
    memory = {line.split(':', 1)[0]: int(line.split(':', 1)[1].split()[0]) * 1024
              for line in Path('/proc/meminfo').read_text().splitlines()}
    page_size = os.sysconf('SC_PAGE_SIZE')
    changes = plan(before, memory['MemAvailable'], page_size)
    print(json.dumps({'before': before, 'host_available_bytes': memory['MemAvailable'], 'proposed_memory_high': changes, 'application': application_health()}), flush=True)
    if not args.apply:
        print('No limits changed.' if not changes else 'Read-only plan; no limits changed.', flush=True)
        return
    if changes:
        backup = Path(tempfile.mkdtemp(prefix='betfair-headroom-', dir='/var/tmp'))
        os.chmod(backup, 0o700)
        (backup / 'before.json').write_text(json.dumps(before, indent=2))
        for unit, target in changes.items():
            path = Path('/etc/systemd/system') / (unit + '.d') / 'zzzz-bf-memory-headroom.conf'
            if path.exists():
                (backup / (unit + '.conf')).write_bytes(path.read_bytes())
            section = 'Slice' if unit.endswith('.slice') else 'Service'
            atomic(path, '[' + section + ']\nMemoryHigh=' + str(target) + '\n')
        command(['systemctl', 'daemon-reload'])
        # Raising the parent first avoids keeping the child throttled through its ancestor.
        for unit in sorted(changes, key=lambda name: not name.endswith('.slice')):
            if unit in changes:
                command(['systemctl', 'set-property', '--runtime', unit, 'MemoryHigh=' + str(changes[unit])])
        after = snapshot()
        for unit in before.keys() & after.keys():
            if after[unit]['max'] != before[unit]['max']:
                raise RuntimeError('Unexpected hard-limit change')
            if unit in changes and after[unit]['high'] != page_aligned_limit(changes[unit], page_size):
                raise RuntimeError('MemoryHigh did not apply')
        print(json.dumps({'applied': True, 'backup': str(backup), 'after': after}), flush=True)
        print('Hard limits retained. No services restarted; no queue, cache or application data changed.', flush=True)
    else:
        after = before
        print('Existing soft limits need no further increase; checking live recovery without changing them.', flush=True)
    if args.no_observe:
        return
    tracked = {unit for unit, item in after.items() if unit in PRIMARY_UNITS or unit in changes or item['current'] >= item['high'] * .9}
    previous = after
    for sample in range(3):
        time.sleep(20)
        current = snapshot()
        increases = {unit: current[unit]['events'].get('high', 0) - previous[unit]['events'].get('high', 0) for unit in current.keys() & previous.keys()}
        local_increases = {unit: max(0, current[unit]['local_events'].get('high', 0) - previous[unit]['local_events'].get('high', 0)) for unit in current.keys() & previous.keys()}
        print(json.dumps({'sample': sample + 1, 'utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'cgroups': {unit: current[unit] for unit in tracked if unit in current}, 'high_event_increase': {unit: value for unit, value in increases.items() if value or unit in tracked}, 'local_high_event_increase': {unit: value for unit, value in local_increases.items() if value or unit in tracked}, 'application': application_health()}), flush=True)
        previous = current


if __name__ == '__main__':
    main()
