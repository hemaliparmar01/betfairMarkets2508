import importlib.util
import os
from pathlib import Path
import tempfile
import time
import unittest
from unittest.mock import patch
from types import SimpleNamespace

spec = importlib.util.spec_from_file_location('betfair_maintenance', Path(__file__).resolve().parents[2] / 'main/betfair-maintenance.py')
maintenance = importlib.util.module_from_spec(spec)
spec.loader.exec_module(maintenance)


class BetfairMaintenanceTest(unittest.TestCase):
    def test_snapshots_only_select_old_closed_numeric_temp_files(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            names = ['temp-12.rdb', 'temp-13.rdb', 'temp-14.rdb', 'dump.rdb', 'appendonly.aof', 'temp-copy.rdb']
            now = time.time()
            for name in names:
                (root / name).write_text('data')
                os.utime(root / name, (now - 172800, now - 172800))
            os.utime(root / 'temp-14.rdb', (now, now))
            opened = (root / 'temp-13.rdb').stat()
            (root / 'temp-15.rdb').symlink_to(root / 'dump.rdb')
            candidates = maintenance.snapshot_candidates(root, {(opened.st_dev, opened.st_ino)}, now)
            self.assertEqual(['temp-12.rdb'], [path.name for path, _ in candidates])

    def test_open_inode_collection_follows_fd_targets_and_ignores_vanished_processes(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            (root / '123/fd').mkdir(parents=True)
            target = root / 'data'
            target.write_text('data')
            (root / '123/fd/4').symlink_to(target)
            (root / '123/fd/5').symlink_to(root / 'missing')
            (root / 'sys').mkdir()
            value = target.stat()
            self.assertEqual({(value.st_dev, value.st_ino)}, maintenance.collect_open_inodes(root))

    def test_quarantine_cleanup_respects_grace_and_unknown_directory_names(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            old = root / 'reset-football-1700000000-0123456789abcdef'
            fresh = root / 'expired-tennis-1700000900-0123456789abcdef'
            unknown = root / 'fixtures'
            for path in [old, fresh, unknown]:
                path.mkdir()
                (path / 'record.gz').write_text('data')
            maintenance.clean_quarantine(root, True, grace=300, now=1700001000)
            self.assertFalse(old.exists())
            self.assertTrue(fresh.exists())
            self.assertTrue(unknown.exists())

    def test_dry_run_does_not_delete_retired_payloads(self):
        with tempfile.TemporaryDirectory() as folder:
            root = Path(folder)
            old = root / 'expired-football-1700000000-0123456789abcdef'
            old.mkdir()
            (old / 'record.gz').write_text('data')
            maintenance.clean_quarantine(root, False, grace=300, now=1700001000)
            self.assertTrue((old / 'record.gz').exists())

    def test_streaming_deletion_is_bounded_and_can_resume_without_following_symlinks(self):
        with tempfile.TemporaryDirectory() as folder:
            base = Path(folder)
            outside = base / 'outside'
            outside.mkdir()
            (outside / 'protected').write_text('keep')
            root = base / 'retired'
            (root / 'parts').mkdir(parents=True)
            (root / 'parts/one').write_text('old')
            (root / 'parts/two').write_text('old')
            (root / 'link').symlink_to(outside, target_is_directory=True)
            self.assertFalse(maintenance.remove_tree_bounded(root, time.monotonic() + 5, [1]))
            self.assertTrue(root.exists())
            self.assertTrue(maintenance.remove_tree_bounded(root, time.monotonic() + 5, [100]))
            self.assertTrue((outside / 'protected').exists())

    def test_snapshot_cleanup_keeps_a_live_writer_pid_even_when_its_file_is_closed(self):
        with tempfile.TemporaryDirectory() as folder:
            base = Path(folder)
            root = base / 'redis'
            proc = base / 'proc'
            root.mkdir()
            (proc / '12/fd').mkdir(parents=True)
            now = time.time()
            for name in ['temp-12.rdb', 'temp-13.rdb', 'dump.rdb']:
                (root / name).write_text('data')
                os.utime(root / name, (now - 7200, now - 7200))
            maintenance.clean_snapshots(root, True, age=3600, proc=proc)
            self.assertTrue((root / 'temp-12.rdb').exists())
            self.assertFalse((root / 'temp-13.rdb').exists())
            self.assertTrue((root / 'dump.rdb').exists())

    def test_resource_pause_records_ownership_before_stopping_only_its_known_feeds(self):
        with tempfile.TemporaryDirectory() as folder:
            state = Path(folder) / 'state.json'
            calls = []
            def fake_run(args, timeout=25):
                calls.append(args)
                if args[1] == 'is-active':
                    return SimpleNamespace(stdout='active', stderr='', returncode=0)
                self.assertTrue(state.exists())
                return SimpleNamespace(stdout='', stderr='', returncode=0)
            with patch.object(maintenance, 'STATE', state), patch.object(maintenance, 'run', fake_run):
                maintenance.update_feed_guard(['disk_low'], False, True)
            stops = [args for args in calls if args[1] == 'stop']
            self.assertEqual([['systemctl', 'stop', *maintenance.FEEDS]], stops)

    def test_pressure_and_recovery_use_hysteresis_and_require_redis_health(self):
        gib = 1024**3
        self.assertEqual(['disk_low'], maintenance.pressure_reasons(10*gib, 20*gib, 8*gib, gib, 4*gib))
        self.assertEqual(['host_memory_low', 'redis_memory_high', 'inodes_low'], maintenance.pressure_reasons(30*gib, 20*gib, gib, 4*gib, 4*gib, .05))
        self.assertFalse(maintenance.healthy_to_resume(22*gib, 25*gib, 8*gib, gib, 4*gib))
        self.assertFalse(maintenance.healthy_to_resume(30*gib, 25*gib, 8*gib, None, 4*gib))
        self.assertTrue(maintenance.healthy_to_resume(30*gib, 25*gib, 8*gib, gib, 4*gib))


if __name__ == '__main__':
    unittest.main()
