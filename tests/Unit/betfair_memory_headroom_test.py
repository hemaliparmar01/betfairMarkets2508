import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('headroom', Path(__file__).parents[2] / 'main/betfair-memory-headroom.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)
GIB = 1024**3


class MemoryHeadroomTest(unittest.TestCase):
    def entry(self, current=2.1 * GIB, high=2 * GIB, maximum=4 * GIB, events=10):
        return {'current': int(current), 'high': high, 'max': maximum, 'events': {'high': events}}

    def test_confirmed_throttling_lifts_only_soft_limit_with_finite_hard_limit(self):
        item = self.entry()
        self.assertEqual({'receiver': 3865468928}, module.plan({'receiver': item}, 20 * GIB))
        self.assertEqual(4 * GIB, item['max'])

    def test_old_high_events_without_current_pressure_do_not_trigger_a_change(self):
        self.assertEqual({}, module.plan({'receiver': self.entry(current=GIB)}, 20 * GIB))

    def test_high_usage_without_throttling_evidence_does_not_trigger_a_change(self):
        self.assertEqual({}, module.plan({'receiver': self.entry(events=0)}, 20 * GIB))

    def test_low_host_headroom_refuses_the_repair(self):
        with self.assertRaisesRegex(RuntimeError, 'Insufficient'):
            module.plan({'receiver': self.entry()}, 5 * GIB)

    def test_unbounded_or_unexpected_hard_limit_is_rejected(self):
        for maximum in (0, 32 * GIB):
            with self.assertRaisesRegex(RuntimeError, 'finite'):
                module.plan({'receiver': self.entry(maximum=maximum)}, 20 * GIB)

    def test_parent_and_receiver_are_planned_independently(self):
        items = {'receiver': self.entry(), 'parent': self.entry(current=6.2 * GIB, high=6 * GIB, maximum=8 * GIB)}
        self.assertEqual({'receiver': 3865468928, 'parent': 7730937856}, module.plan(items, 20 * GIB))

    def test_already_adjusted_soft_limit_is_idempotent(self):
        self.assertEqual({}, module.plan({'receiver': self.entry(high=4 * GIB * 9 // 10)}, 20 * GIB))

    def test_production_receiver_target_is_aligned_to_linux_pages(self):
        item = self.entry(current=2206314496, high=2103427072, maximum=4206858240, events=92162)
        self.assertEqual({'receiver': 3786170368}, module.plan({'receiver': item}, 18266279936))

    def test_fractional_page_request_matches_the_kernel_rounded_value(self):
        self.assertEqual(3786170368, module.page_aligned_limit(3786172416, 4096))

    def test_larger_memory_pages_are_supported(self):
        self.assertEqual(3786162176, module.page_aligned_limit(3786172416, 16384))

    def test_invalid_memory_page_size_is_rejected(self):
        for size in (0, -1, 3000):
            with self.assertRaises(ValueError):
                module.page_aligned_limit(3786172416, size)

    def test_child_throttling_is_detected_when_parent_is_below_its_limit(self):
        worker = self.entry(current=600 * 1024**2, high=512 * 1024**2, maximum=2 * GIB, events=900)
        worker['local_events'] = {'high': 900}
        parent = self.entry(current=6 * GIB, high=7 * GIB, maximum=8 * GIB, events=900)
        parent['local_events'] = {'high': 0}
        self.assertEqual({'worker': 1932734464}, module.plan({'worker': worker, 'parent': parent}, 16 * GIB))

    def test_inherited_high_events_do_not_falsely_raise_parent_limit(self):
        parent = self.entry(current=7.1 * GIB, high=7 * GIB, maximum=8 * GIB, events=1000)
        parent['local_events'] = {'high': 0}
        self.assertEqual({}, module.plan({'parent': parent}, 16 * GIB))

    def test_known_sports_units_exclude_billing_and_alert_workers(self):
        self.assertIn('bfmarkets-production-realtime@football.service', module.UNITS)
        self.assertIn('bfmarkets-production-queue-ingest-horseracing.service', module.UNITS)
        self.assertFalse(any('payment' in unit or 'alert' in unit or 'default' in unit for unit in module.UNITS))


if __name__ == '__main__':
    unittest.main()
