#!/usr/bin/env python3
"""Recover a stalled receiver only; do not restart workers or touch their journals."""
import argparse
import json
import os
from pathlib import Path
import subprocess
import tempfile
import time

APP = Path(__file__).resolve().parents[1]
UNIT = 'bfmarkets-production-betfair.service'


def run(args, timeout=20):
    return subprocess.run(args, cwd=APP, capture_output=True, text=True, timeout=timeout)


def should_restart(stale, pid, previous, now):
    return (stale and previous.get('stale') is True and previous.get('pid') == pid
            and 30 <= now - previous.get('at', 0) <= 180)


def write_state(path, state):
    descriptor, temporary = tempfile.mkstemp(prefix='.betfair-watchdog-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'w') as stream:
            json.dump(state, stream)
            stream.flush()
            os.fsync(stream.fileno())
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    if APP != Path('/www/wwwroot/bfmarketsanalytics.com'):
        raise RuntimeError('Watchdog is restricted to the production application path')
    if args.apply and os.geteuid() != 0:
        raise RuntimeError('--apply requires root')
    if run(['systemctl', 'is-active', '--quiet', UNIT]).returncode:
        print('Receiver is inactive; watchdog leaves it unchanged')
        return
    pid = run(['systemctl', 'show', UNIT, '--property=MainPID', '--value']).stdout.strip()
    if not pid.isdigit() or int(pid) <= 0:
        raise RuntimeError('Receiver PID could not be confirmed')
    entered = run(['systemctl', 'show', UNIT, '--property=ActiveEnterTimestampMonotonic', '--value']).stdout.strip()
    if not entered.isdigit() or int(entered) <= 0:
        raise RuntimeError('Receiver startup time could not be confirmed')
    if time.monotonic() - int(entered) / 1_000_000 < 180:
        print('Receiver is within startup grace period; leaving it unchanged')
        return
    result = run(['runuser', '-u', 'www', '--', '/www/server/php/83/bin/php',
                  '-c', '/etc/php/8.3/cli-custom/php.ini', 'artisan', 'betfair:transport-health', '--max-age=180'])
    if result.returncode not in (0, 1):
        raise RuntimeError('Heartbeat check failed; receiver has not been restarted')
    health = json.loads(result.stdout.strip())
    print(json.dumps(health), flush=True)
    if not args.apply:
        print('Read-only check; no restart performed')
        return
    state_dir = Path('/run/bfmarkets')
    if state_dir.is_symlink():
        raise RuntimeError('Unexpected watchdog state directory')
    state_dir.mkdir(mode=0o700, exist_ok=True)
    state_path = state_dir / 'betfair-watchdog.json'
    if state_path.is_symlink():
        raise RuntimeError('Unexpected watchdog state path')
    try:
        previous = json.loads(state_path.read_text()) if state_path.exists() else {}
    except json.JSONDecodeError:
        previous = {}
    stale = result.returncode == 1 and health.get('restart_suggested') is True
    current = {'pid': pid, 'stale': stale, 'at': time.time()}
    write_state(state_path, current)
    if not should_restart(stale, pid, previous, time.time()):
        return
    if run(['systemctl', 'show', UNIT, '--property=MainPID', '--value']).stdout.strip() != pid:
        return
    if run(['systemctl', 'is-active', '--quiet', UNIT]).returncode:
        return
    restarted = run(['systemctl', 'restart', UNIT], timeout=120)
    if restarted.returncode:
        raise RuntimeError('Receiver restart failed; inspect systemd journal')
    write_state(state_path, {'stale': False, 'at': time.time()})
    print('Restarted stalled Betfair receiver. Pending deliveries retained.', flush=True)


if __name__ == '__main__':
    main()
