#!/usr/bin/env python3
"""Bounded cleanup of explicitly retired sports data and abandoned RDB temp files."""
import argparse
import errno
import json
import os
from pathlib import Path
import re
import stat
import subprocess
import tempfile
import time

APP = Path('/www/wwwroot/bfmarketsanalytics.com')
SPORTS = r'(?:football|tennis|basketball|cricket|icehockey|americanfootball|baseball|horseracing|greyhounds)'
QUARANTINE_NAME = re.compile(r'(?:reset|expired)-' + SPORTS + r'-(\d{10})-[a-f0-9]{16}\Z')
TEMP_RDB = re.compile(r'temp-[0-9]+\.rdb\Z')
STATE = Path('/run/bfmarkets-maintenance-state.json')
SETTINGS = Path('/etc/bfmarkets-maintenance.json')
FEEDS = ['bfmarkets-production-betfair.service', 'bfmarkets-production-sports-api-pro.service']


def emit(event, **fields):
    print(json.dumps({'utc': time.strftime('%Y-%m-%dT%H:%M:%SZ', time.gmtime()), 'event': event, **fields}), flush=True)


def run(args, timeout=25):
    return subprocess.run(args, cwd=APP, capture_output=True, text=True, timeout=timeout)


def atomic_json(path, value):
    descriptor, temporary = tempfile.mkstemp(prefix='.maintenance-', dir=path.parent)
    try:
        with os.fdopen(descriptor, 'w') as output:
            json.dump(value, output)
            output.flush()
            os.fsync(output.fileno())
        os.chmod(temporary, 0o600)
        os.replace(temporary, path)
    finally:
        if os.path.exists(temporary):
            os.unlink(temporary)


def collect_open_inodes(proc=Path('/proc')):
    result = set()
    for process in proc.iterdir():
        if not process.name.isdigit():
            continue
        try:
            for descriptor in (process / 'fd').iterdir():
                try:
                    value = descriptor.stat()
                    result.add((value.st_dev, value.st_ino))
                except (FileNotFoundError, ProcessLookupError):
                    pass
        except (FileNotFoundError, ProcessLookupError):
            pass
        # Permission failures abort deletion rather than treating unknown files as closed.
    return result


def snapshot_candidates(root, open_inodes, now, age=86400):
    result = []
    for entry in root.iterdir():
        if not TEMP_RDB.fullmatch(entry.name):
            continue
        value = entry.lstat()
        if stat.S_ISREG(value.st_mode) and value.st_mtime <= now - age and (value.st_dev, value.st_ino) not in open_inodes:
            result.append((entry, value))
    return result


def clean_snapshots(root, apply, age=3600, proc=Path('/proc')):
    open_inodes = collect_open_inodes(proc)
    total = 0
    for path, original in snapshot_candidates(root, open_inodes, time.time(), max(300, age))[:200]:
        if (proc / path.stem.split("-", 1)[1]).exists():
            continue
        current = path.lstat()
        if (current.st_dev, current.st_ino, current.st_mtime_ns, current.st_size) != (original.st_dev, original.st_ino, original.st_mtime_ns, original.st_size):
            continue
        if apply:
            path.unlink()
        total += current.st_size
        emit('abandoned_snapshot', file=path.name, bytes=current.st_size, applied=apply)
    return total


def remove_at(parent_fd, name, deadline, remaining):
    if time.monotonic() >= deadline or remaining[0] <= 0:
        return False
    flags = os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW
    directory_fd = os.open(name, flags, dir_fd=parent_fd)
    try:
        with os.scandir(directory_fd) as entries:
            for entry in entries:
                if time.monotonic() >= deadline or remaining[0] <= 0:
                    return False
                try:
                    complete = remove_at(directory_fd, entry.name, deadline, remaining)
                    if not complete:
                        return False
                except OSError as error:
                    if error.errno == errno.ENOENT:
                        continue
                    if error.errno not in (errno.ENOTDIR, errno.ELOOP):
                        raise
                    os.unlink(entry.name, dir_fd=directory_fd)
                    remaining[0] -= 1
    finally:
        os.close(directory_fd)
    if time.monotonic() >= deadline or remaining[0] <= 0:
        return False
    os.rmdir(name, dir_fd=parent_fd)
    remaining[0] -= 1
    return True


def remove_tree_bounded(root, deadline, remaining):
    parent_fd = os.open(root.parent, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        return remove_at(parent_fd, root.name, deadline, remaining)
    finally:
        os.close(parent_fd)


def clean_quarantine(root, apply, grace=300, seconds=20, limit=100000, now=None):
    if root.is_symlink():
        raise RuntimeError('Quarantine root must not be a symlink')
    if not root.exists():
        return 0
    now = time.time() if now is None else now
    deadline = time.monotonic() + seconds
    remaining = [limit]
    root_fd = os.open(root, os.O_RDONLY | os.O_DIRECTORY | os.O_NOFOLLOW)
    try:
        with os.scandir(root_fd) as entries:
            for entry in entries:
                if time.monotonic() >= deadline or remaining[0] <= 0:
                    break
                match = QUARANTINE_NAME.fullmatch(entry.name)
                if not match or not entry.is_dir(follow_symlinks=False) or int(match[1]) > now - max(0, grace):
                    continue
                if apply:
                    complete = remove_at(root_fd, entry.name, deadline, remaining)
                else:
                    complete = False
                    remaining[0] -= 1
                emit('retired_delivery_cleanup', directory=entry.name, completed=complete, applied=apply)
    finally:
        os.close(root_fd)
    return limit - remaining[0]


def pressure_reasons(disk_free, disk_low, available_memory, used_redis, redis_limit, inode_free_ratio=1):
    result = []
    if disk_free < disk_low:
        result.append('disk_low')
    if available_memory < 2 * 1024**3:
        result.append('host_memory_low')
    if used_redis is not None and redis_limit and used_redis >= redis_limit * 0.80:
        result.append('redis_memory_high')
    if inode_free_ratio < 0.10:
        result.append('inodes_low')
    return result


def healthy_to_resume(disk_free, disk_high, available_memory, used_redis, redis_limit, inode_free_ratio=1):
    return (disk_free >= disk_high and available_memory >= 4 * 1024**3
            and used_redis is not None and (not redis_limit or used_redis < redis_limit * 0.65)
            and inode_free_ratio >= 0.15)


def update_feed_guard(reasons, healthy, apply):
    state = json.loads(STATE.read_text()) if STATE.exists() else {'paused': []}
    owned = set(state.get('paused', [])) & set(FEEDS)
    if reasons:
        emit('resource_pressure', level='warning', reasons=reasons, applied=apply)
        if apply:
            selected = [unit for unit in FEEDS if run(['systemctl', 'is-active', unit]).stdout.strip() in ('active', 'activating', 'reloading')]
            if selected:
                owned.update(selected)
                atomic_json(STATE, {'paused': sorted(owned), 'reasons': reasons, 'at': time.time()})
                stopped = run(['systemctl', 'stop', *selected], timeout=45)
                if stopped.returncode != 0:
                    emit('receiver_pause_incomplete', level='error', error=stopped.stderr[-500:])
    elif healthy and owned and not Path('/run/bfmarkets-maintenance.hold').exists():
        for unit in list(owned):
            if apply and run(['systemctl', 'start', unit], timeout=45).returncode == 0:
                owned.remove(unit)
                emit('receiver_resumed', unit=unit)
    if apply:
        atomic_json(STATE, {'paused': sorted(owned), 'reasons': reasons, 'at': time.time()})


def main():
    parser = argparse.ArgumentParser()
    parser.add_argument('--apply', action='store_true')
    args = parser.parse_args()
    if args.apply and os.geteuid() != 0:
        raise RuntimeError('Automatic cleanup requires root')
    settings = json.loads(SETTINGS.read_text())
    expected = (APP / 'storage/app/betfair-odds-inbox-expired').resolve()
    quarantine = Path(settings['quarantine_path'])
    if quarantine.is_symlink() or quarantine.resolve() != expected:
        raise RuntimeError('Unexpected quarantine path')
    command = ['runuser', '-u', 'www', '--', '/www/server/php/83/bin/php', '-c', '/etc/php/8.3/cli-custom/php.ini', str(APP / 'artisan'), 'betfair:retention']
    result = run([*command, '--status'])
    status = json.loads(result.stdout) if result.returncode == 0 else {}
    fs = os.statvfs(APP)
    memory = dict(line.split(':', 1) for line in Path('/proc/meminfo').read_text().splitlines())
    available = int(memory['MemAvailable'].split()[0]) * 1024
    free = fs.f_bavail * fs.f_frsize
    inode_ratio = fs.f_favail / fs.f_files if fs.f_files else 1
    used = status.get('used_memory')
    limit = int(settings['redis_memory_limit'])
    reasons = pressure_reasons(free, settings['disk_low_bytes'], available, used, limit, inode_ratio)
    healthy = healthy_to_resume(free, settings['disk_resume_bytes'], available, used, limit, inode_ratio)
    update_feed_guard(reasons, healthy, args.apply)
    if args.apply and (status.get('maxmemory') != limit or status.get('maxmemory_policy') != 'noeviction'):
        enforced = run([*command, '--apply', '--memory-limit=' + str(limit)])
        emit('redis_memory_policy', succeeded=enforced.returncode == 0, result=enforced.stdout[-1500:], error=enforced.stderr[-500:])
    if status.get('enabled'):
        sweep = run([*command, *(['--apply'] if args.apply else []), '--seconds=10', '--limit=5000'], timeout=35)
        emit('stale_inbox_sweep', succeeded=sweep.returncode == 0, output=sweep.stdout[-3000:], error=sweep.stderr[-500:])
    clean_quarantine(quarantine, args.apply, int(settings.get('quarantine_grace_seconds', 300)))
    directory = Path(settings['redis_directory'])
    if directory.is_symlink() or directory.resolve() != Path('/var/lib/redis') or not directory.is_dir():
        raise RuntimeError('Unexpected Redis data directory')
    clean_snapshots(directory, args.apply, age=300 if 'disk_low' in reasons else 3600)
    emit('maintenance_complete', disk_free_bytes=free, available_memory_bytes=available, redis_used_bytes=used, applied=args.apply)


if __name__ == '__main__':
    try:
        main()
    except Exception as error:
        emit('maintenance_failed', level='error', error=str(error))
        raise
