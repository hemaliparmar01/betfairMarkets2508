import importlib.util
from pathlib import Path
import unittest

spec = importlib.util.spec_from_file_location('verifier', Path(__file__).parents[2] / 'main/betfair-pipeline-verifier.py')
module = importlib.util.module_from_spec(spec)
spec.loader.exec_module(module)


class PipelineVerificationTest(unittest.TestCase):
    def sample(self):
        return {'market_activity': {'feed_health': {'prematch': {'state': 'live'}}, 'visibility_reasons': {'visible': 10}},
                'active_inboxes': {'football': {'pending_deliveries': 5, 'lower_bound': False}},
                'processing': {'football': {'input_seconds_old': 2, 'batch_read_ms': 100, 'processing_ms': 400}}}

    def test_live_fresh_data_with_shrinking_backlog_passes(self):
        self.assertTrue(module.recovered_sample(self.sample(), 10))

    def test_active_but_disconnected_feed_fails(self):
        data = self.sample()
        data['market_activity']['feed_health']['prematch']['state'] = 'disconnected'
        self.assertFalse(module.recovered_sample(data, 10))

    def test_all_stale_books_fail_even_when_feed_is_live(self):
        data = self.sample()
        data['market_activity']['visibility_reasons'] = {'stale_or_session_mismatch': 9000}
        self.assertFalse(module.recovered_sample(data, 10))

    def test_growing_backlog_fails_despite_visible_rows(self):
        self.assertFalse(module.recovered_sample(self.sample(), 1))

    def test_near_ttl_latency_fails_despite_batch_completions(self):
        data = self.sample()
        data['processing']['football']['input_seconds_old'] = 299
        self.assertFalse(module.recovered_sample(data, 10))

    def test_idle_market_without_pending_updates_can_remain_healthy(self):
        data = self.sample()
        data['active_inboxes']['football']['pending_deliveries'] = 0
        data['processing']['football']['input_seconds_old'] = 299
        self.assertTrue(module.recovered_sample(data, 0))

    def test_legitimate_liquidity_filter_rejection_does_not_fake_a_pipeline_failure(self):
        data = self.sample()
        data['market_activity']['visibility_reasons'] = {'minimum_size': 20, 'size_ratio': 30}
        self.assertTrue(module.recovered_sample(data, 10))

    def test_incomplete_inbox_counts_cannot_verify_recovery(self):
        data = self.sample()
        data['active_inboxes']['football']['lower_bound'] = True
        self.assertFalse(module.recovered_sample(data, 10))

    def test_missing_processing_sample_with_pending_work_fails_safely(self):
        data = self.sample()
        data['processing']['football'] = None
        self.assertFalse(module.recovered_sample(data, 10))

    def test_phase_timings_distinguish_reading_from_processing(self):
        data = self.sample()
        self.assertEqual('quote_processing_and_cache_write', module.bottleneck(data))
        data['processing']['football']['batch_read_ms'] = 5000
        self.assertEqual('inbox_read_and_chunk_preparation', module.bottleneck(data))
        del data['processing']['football']['batch_read_ms']
        self.assertEqual('phase_metrics_unavailable', module.bottleneck(data))

    def test_detailed_timings_identify_database_or_redis_cost_without_weakening_recovery(self):
        data = self.sample()
        row = data['processing']['football']
        row['processing_phases'] = {'database_write_ms': 300, 'redis_write_ms': 25}
        self.assertEqual('database_write_ms', module.bottleneck(data))
        row['processing_phases']['redis_write_ms'] = 350
        self.assertEqual('redis_write_ms', module.bottleneck(data))
        row['batch_read_ms'] = 500
        self.assertEqual('inbox_read_and_chunk_preparation', module.bottleneck(data))
        row['input_seconds_old'] = 299
        self.assertFalse(module.recovered_sample(data, 10))


if __name__ == '__main__':
    unittest.main()
