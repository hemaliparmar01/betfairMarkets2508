import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('betfair_watchdog', Path(__file__).resolve().parents[2] / 'main/betfair-watchdog.py')
watchdog = importlib.util.module_from_spec(spec)
spec.loader.exec_module(watchdog)


class BetfairWatchdogTest(unittest.TestCase):
    def test_only_two_recent_stale_samples_of_the_same_process_allow_restart(self):
        self.assertTrue(watchdog.should_restart(True, '123', {'pid': '123', 'stale': True, 'at': 1000}, 1060))

    def test_a_single_sample_or_a_new_receiver_does_not_restart(self):
        self.assertFalse(watchdog.should_restart(True, '123', {}, 1060))
        self.assertFalse(watchdog.should_restart(True, '124', {'pid': '123', 'stale': True, 'at': 1000}, 1060))

    def test_healthy_or_unconfirmed_previous_samples_do_not_restart(self):
        self.assertFalse(watchdog.should_restart(False, '123', {'pid': '123', 'stale': True, 'at': 1000}, 1060))
        self.assertFalse(watchdog.should_restart(True, '123', {'pid': '123', 'stale': False, 'at': 1000}, 1060))

    def test_samples_too_close_too_old_or_in_the_future_do_not_restart(self):
        for previous_at in [1059, 1, 1100]:
            self.assertFalse(watchdog.should_restart(True, '123', {'pid': '123', 'stale': True, 'at': previous_at}, 1060))


if __name__ == '__main__':
    unittest.main()
