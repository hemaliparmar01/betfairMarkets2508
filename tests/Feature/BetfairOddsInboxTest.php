<?php

namespace Tests\Feature;

use App\Console\Commands\ListenBetfairOdds;
use App\Jobs\DrainBetfairOdds;
use App\Jobs\ProcessBetfairOdds;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairOrderBook;
use App\Services\BetfairPendingOdds;
use App\Services\SportsMatchCache;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\TestWith;
use ReflectionMethod;
use ReflectionProperty;
use Revolt\EventLoop;
use Tests\TestCase;

class BetfairOddsInboxTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $this->root = '/private/tmp/bfmarkets-sports-tests-inbox/'.bin2hex(random_bytes(12));
        config(['services.betfair_inbox_path' => $this->root, 'services.betfair_inbox_batch_observations' => 2]);
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->root);
        File::deleteDirectory($this->root.'-expired');
        parent::tearDown();
    }

    public function test_large_compact_snapshot_journals_small_groups_and_runs_heartbeat_callbacks_without_losing_observations(): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        Bus::fake();
        $sequence = 100;
        Redis::shouldReceive('incr')->with('Betfair:processing:sequence')->twice()->andReturnUsing(function () use (&$sequence): int {
            return ++$sequence;
        });
        $written = [];
        $inbox = \Mockery::mock(BetfairOddsInbox::class);
        $inbox->shouldReceive('append')->times(50)->andReturnUsing(function ($sport, $feed, $id, $event, $sequence) use (&$written): void {
            $written[$id] = compact('sport', 'feed', 'event', 'sequence');
        });
        $this->app->instance(BetfairOddsInbox::class, $inbox);
        $changed = [];
        foreach (range(1, 52) as $id) {
            $changed[$id] = BetfairOrderBook::fromArray($this->event(2 + $id / 100));
        }
        $pending = ['prematch' => []];
        $heartbeatRan = false;
        EventLoop::defer(function () use (&$heartbeatRan): void {
            $heartbeatRan = true;
        });

        (new ReflectionMethod(ListenBetfairOdds::class, 'bufferChangedEvents'))->invokeArgs(app(ListenBetfairOdds::class), [&$changed, &$pending, 'prematch', 10.5]);

        $this->assertTrue($heartbeatRan);
        $this->assertSame([], $changed);
        $this->assertSame(range(1, 50), array_keys($written));
        $this->assertSame([51, 52], array_keys($pending['prematch']));
        $this->assertSame(101, $written[25]['sequence']);
        $this->assertSame(102, $written[26]['sequence']);
        foreach ($written as $id => $record) {
            $this->assertSame(2 + $id / 100, $record['event']['markets'][0]['backOdds']);
            $this->assertSame(10.5, $record['event']['_liquidity_session']);
            $this->assertNotEmpty($record['event']['_odds_updates']);
        }
        Bus::assertDispatched(DrainBetfairOdds::class, 1);
    }

    public function test_snapshot_journal_failure_retains_unwritten_events_and_recovers_on_the_next_group(): void
    {
        config(['cache.stores.redis.driver' => 'array']);
        Cache::purge('redis');
        Bus::fake();
        Redis::shouldReceive('incr')->with('Betfair:processing:sequence')->andReturn(1, 2);
        $calls = 0;
        $written = [];
        $inbox = \Mockery::mock(BetfairOddsInbox::class);
        $inbox->shouldReceive('append')->andReturnUsing(function ($sport, $feed, $id, $event) use (&$calls, &$written): void {
            if (++$calls === 1) {
                throw new \RuntimeException('Temporary journal outage');
            }
            $written[$id] = $event;
        });
        $this->app->instance(BetfairOddsInbox::class, $inbox);
        $changed = array_fill(1, 51, BetfairOrderBook::fromArray($this->event()));
        $pending = ['prematch' => []];

        (new ReflectionMethod(ListenBetfairOdds::class, 'bufferChangedEvents'))->invokeArgs(app(ListenBetfairOdds::class), [&$changed, &$pending, 'prematch', 10.5]);

        $this->assertSame(range(1, 50), array_keys($written));
        $this->assertSame([51], array_keys($pending['prematch']));
        $this->assertSame([], $changed);
    }

    #[TestWith(['horse_prematch', 'HorseRacing', 'snapshot_missing'])]
    #[TestWith(['greyhounds', 'Greyhounds', 'removed'])]
    public function test_racing_snapshot_membership_uses_identity_scan_without_loading_all_market_data(string $feed, string $prefix, string $marker): void
    {
        $cache = \Mockery::mock(SportsMatchCache::class);
        $cache->shouldReceive('active')->andReturnTrue();
        $cache->shouldReceive('index')->never();
        $cache->shouldReceive('read')->never();
        $cache->shouldReceive('identities')->once()->andReturn((static function (): \Generator {
            yield ['betfair_match_id' => '1', 'result_status' => 'Prematch'];
            yield ['betfair_match_id' => '2', 'result_status' => 'Prematch'];
            yield ['betfair_match_id' => '3', 'result_status' => 'Finished'];
            yield ['betfair_match_id' => null, 'result_status' => 'Prematch'];
        })());
        $this->app->instance(SportsMatchCache::class.':'.$prefix, $cache);

        $missing = (new ReflectionMethod(ListenBetfairOdds::class, 'missingSnapshotEvents'))->invoke(app(ListenBetfairOdds::class), $feed, ['1' => BetfairOrderBook::fromArray($this->event())]);

        $this->assertSame([2 => [$marker => true]], $missing);
    }

    private function liveSession(float $session, string $state = 'live'): void
    {
        config(['cache.stores.redis.driver' => 'array', 'betfair_retention.enabled' => false]);
        Cache::purge('redis');
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => $session]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => $state, 'at' => time()]);
    }

    public function test_previous_session_is_archived_and_current_session_for_the_same_event_is_read_in_one_batch(): void
    {
        $this->liveSession(1797009049.5118);
        $inbox = new BetfairOddsInbox;
        $old = $this->event() + ['_liquidity_session' => 1797008163.0131];
        $new = $this->event(2.5) + ['_liquidity_session' => 1797009049.5118];
        $inbox->append('football', 'prematch', 'one', $old, 10, time() - 300);
        $inbox->append('football', 'prematch', 'one', $new, 11, time());

        $records = $inbox->nextBatch('football', distinctSequences: true, includePartialEvents: true);

        $this->assertCount(1, $records);
        $this->assertSame(11, $records[0]['sequence']);
        $archived = glob($inbox->quarantineRoot().'/superseded-football-*');
        $this->assertCount(1, $archived);
        $raw = json_decode(gzuncompress(file_get_contents($archived[0].'/record.gz')), true);
        $this->assertSame($old, $raw['event']);
    }

    public function test_serialization_rounding_and_newer_session_deliveries_are_preserved(): void
    {
        $this->liveSession(1797009049.5118);
        $inbox = new BetfairOddsInbox;
        foreach ([1797009049.511775, 1797009050.0] as $index => $session) {
            $inbox->append('football', 'prematch', (string) $index, $this->event() + ['_liquidity_session' => $session], $index + 1, time());
        }

        $records = $inbox->nextBatch('football', distinctSequences: true);

        $this->assertCount(2, $records);
        $this->assertSame([], glob($inbox->quarantineRoot().'/superseded-*'));
    }

    public function test_old_session_is_not_archived_until_the_current_feed_is_live(): void
    {
        $this->liveSession(1797009049.5118, 'waiting');
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event() + ['_liquidity_session' => 1797008163.0131], 1, time());

        $record = $inbox->next('football');

        $this->assertSame(1, $record['sequence']);
        $this->assertSame([], glob($inbox->quarantineRoot().'/superseded-*'));
    }

    public function test_racing_unknown_session_and_chains_with_current_quotes_are_never_archived(): void
    {
        $this->liveSession(1797009049.5118);
        $inbox = new BetfairOddsInbox;
        $old = $this->event() + ['_liquidity_session' => 1797008163.0131];
        $inbox->append('horseracing', 'horse_prematch', 'race', $old + ['removed' => true], 1, time());
        $inbox->append('football', 'prematch', 'unknown', $this->event(), 2, time());
        $inbox->append('football', 'prematch', 'chain', $old + ['_next_event' => $this->event() + ['_liquidity_session' => 1797009049.5118]], 3, time());

        $race = $inbox->next('horseracing');
        $records = $inbox->nextBatch('football', distinctSequences: true, includePartialEvents: true);

        $this->assertTrue($race['event']['removed']);
        $this->assertCount(2, $records);
        $this->assertSame([], glob($inbox->quarantineRoot().'/superseded-*'));
    }

    public function test_existing_unversioned_metadata_is_checked_before_its_old_session_parts_are_processed(): void
    {
        $this->liveSession(1797009049.5118);
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'legacy', $this->event() + ['_liquidity_session' => 1797008163.0131], 1, time());
        $path = glob($this->root.'/football/*/meta.json')[0];
        $meta = json_decode(file_get_contents($path), true);
        unset($meta['liquidity_session']);
        file_put_contents($path, json_encode($meta));

        $this->assertNull($inbox->next('football'));
        $this->assertCount(1, glob($inbox->quarantineRoot().'/superseded-football-*'));
    }

    public function test_prepared_old_session_parts_are_archived_intact_after_reconnection(): void
    {
        $this->liveSession(1797008163.0131);
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event() + ['_liquidity_session' => 1797008163.0131], 1, time());
        $prepared = $inbox->next('football');
        $this->assertFileExists($prepared['receipt']);
        $this->liveSession(1797009049.5118);
        $inbox->append('football', 'prematch', 'one', $this->event(2.5) + ['_liquidity_session' => 1797009049.5118], 2, time());

        $current = $inbox->next('football');

        $this->assertSame(2, $current['sequence']);
        $archived = glob($inbox->quarantineRoot().'/superseded-football-*');
        $this->assertCount(1, $archived);
        $this->assertFileExists($archived[0].'/record.gz');
        $this->assertCount(1, glob($archived[0].'/parts/*.gz'));
    }

    public function test_disconnected_transport_and_a_feed_without_a_current_session_frame_keep_deliveries(): void
    {
        $session = (float) time();
        $this->liveSession($session);
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event() + ['_liquidity_session' => $session - 100], 1, time());
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time() - 100, 'session' => $session]);

        $this->assertSame(1, $inbox->next('football')['sequence']);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => $session]);
        Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => time() - 100]);
        $this->assertSame(1, $inbox->next('football')['sequence']);
        $this->assertSame([], glob($inbox->quarantineRoot().'/superseded-*'));
    }

    /** @return array<string, mixed> */
    private function event(float $odds = 2.4): array
    {
        return ['sport' => 'soccer', 'markets' => [['marketId' => 'm', 'runnerId' => 'r', 'backOdds' => $odds, 'layOdds' => 3.5, 'backSize' => 100, 'laySize' => 200]]];
    }

    private function useRedis(): void
    {
        $socket = getenv('BFMARKETS_TEST_REDIS_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Requires a disposable Redis Unix socket.');
        }
        $this->assertStringStartsWith('/private/tmp/bfmarkets-sports-tests-', $socket);
        $prefix = 'inbox-'.bin2hex(random_bytes(12)).':';
        foreach (['default', 'cache'] as $connection) {
            config(['database.redis.'.$connection => ['url' => null, 'host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'persistent' => false]]);
        }
        config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix, 'cache.stores.redis.driver' => 'redis']);
        Redis::purge();
        Redis::purge('cache');
        Cache::purge('redis');
    }

    public function test_a_warm_index_observes_new_deliveries_and_preserves_each_events_sequence(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(2.4), 10, 1000);
        $this->assertSame(10, $inbox->next('football')['sequence']);
        $inbox->append('football', 'prematch', 'one', $this->event(2.5), 9, 999);
        $first = (new BetfairOddsInbox)->next('football');
        $this->assertSame(9, $first['sequence']);
        $inbox->acknowledge('football', $first['receipt']);
        $next = (new BetfairOddsInbox)->next('football');
        $this->assertSame(10, $next['sequence']);
        $this->assertSame(2.4, $next['event']['markets'][0]['backOdds']);
    }

    public function test_journal_rotation_rebuilds_the_index_without_losing_unprocessed_deliveries(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 1, 1000);
        $this->assertSame(1, $inbox->next('football')['sequence']);
        file_put_contents($this->root.'/football/.ready-journal', str_repeat('x', 8388608));
        $inbox->append('football', 'prematch', 'one', $this->event(2.3), 2, 1001);
        $first = (new BetfairOddsInbox)->next('football');
        $this->assertSame(1, $first['sequence']);
        $inbox->acknowledge('football', $first['receipt']);
        $second = $inbox->next('football');
        $this->assertSame(2, $second['sequence']);
        $inbox->acknowledge('football', $second['receipt']);
        $this->assertNull($inbox->next('football'));
    }

    public function test_existing_deliveries_and_a_lost_journal_recover_from_the_durable_directories(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 1, 1000);
        unlink($this->root.'/football/.ready-journal');
        $first = $inbox->next('football');
        $this->assertSame(1, $first['sequence']);
        $inbox->append('football', 'prematch', 'two', $this->event(2.3), 2, 1001);
        unlink($this->root.'/football/.ready-journal');
        $inbox->acknowledge('football', $first['receipt']);
        $this->assertSame('two', (new BetfairOddsInbox)->next('football')['id']);
    }

    public function test_drain_dispatch_remains_unique_while_the_job_is_processing(): void
    {
        $this->useRedis();
        $queue = app('queue')->connection('sports-realtime');
        $pending = $this->mock(BetfairPendingOdds::class);
        $pending->shouldReceive('hasLegacy')->andReturnFalse();
        $pending->shouldReceive('handoff')->once()->andReturnUsing(function () use ($queue): bool {
            DrainBetfairOdds::dispatch('football');
            $this->assertSame(0, $queue->pendingSize('realtime-football'));

            return true;
        });
        DrainBetfairOdds::dispatch('football');
        $this->assertSame(1, $queue->pendingSize('realtime-football'));
        $job = $queue->pop('realtime-football');
        $job->fire();
        $this->assertSame(0, $queue->reservedSize('realtime-football'));
        DrainBetfairOdds::dispatch('football');
        $this->assertSame(1, $queue->pendingSize('realtime-football'));
    }

    public function test_a_duplicate_drain_signal_does_not_retry_while_another_drain_owns_the_sport(): void
    {
        $this->useRedis();
        $lock = Cache::store('redis')->lock('Betfair:drain:football', 75);
        $this->assertTrue($lock->get());
        $queue = app('queue')->connection('sports-realtime');
        $queue->push(new DrainBetfairOdds('football'), '', 'realtime-football');
        try {
            $queue->pop('realtime-football')->fire();
            $this->assertSame(0, $queue->pendingSize('realtime-football'));
            $this->assertSame(0, $queue->delayedSize('realtime-football'));
            $this->assertSame(0, $queue->reservedSize('realtime-football'));
        } finally {
            $lock->release();
        }
    }

    public function test_queued_duplicate_signals_finish_while_one_drain_chain_keeps_the_pending_work(): void
    {
        $this->useRedis();
        $queue = app('queue')->connection('sports-realtime');
        $pending = $this->mock(BetfairPendingOdds::class);
        $pending->shouldReceive('hasLegacy')->andReturnFalse();
        $pending->shouldReceive('handoff')->twice()->andReturn(false, true);
        for ($i = 0; $i < 3; $i++) {
            $queue->push(new DrainBetfairOdds('football'), '', 'realtime-football');
        }
        $queue->pop('realtime-football')->fire();
        $queue->pop('realtime-football')->fire();
        $queue->pop('realtime-football')->fire();
        $this->assertSame(0, $queue->pendingSize('realtime-football'));
        $this->assertSame(1, $queue->delayedSize('realtime-football'));
        $this->assertSame(0, $queue->reservedSize('realtime-football'));
        $redis = $queue->getConnection();
        $key = $queue->getQueue('realtime-football').':delayed';
        $payload = $redis->zrange($key, 0, 0)[0];
        $redis->zadd($key, 0, $payload);
        $queue->pop('realtime-football')->fire();
        $this->assertSame(0, $queue->delayedSize('realtime-football'));
        $this->assertNull(Cache::store('redis')->get('Betfair:drain-chain:football'));
    }

    public function test_batching_only_groups_distinct_events_from_the_same_source_sequence(): void
    {
        $inbox = new BetfairOddsInbox;
        foreach (['one', 'two', 'three'] as $id) {
            $inbox->append('football', 'prematch', $id, $this->event(), 10, 1000);
        }
        $inbox->append('football', 'prematch', 'later', $this->event(2.2), 11, 1001);
        $batch = $inbox->nextBatch('football', 2);
        $this->assertCount(2, $batch);
        $this->assertSame([10, 10], array_column($batch, 'sequence'));
        foreach ($batch as $record) {
            $inbox->acknowledge('football', $record['receipt']);
        }
        $next = $inbox->nextBatch('football');
        $this->assertCount(1, $next);
        $this->assertSame(10, $next[0]['sequence']);
        $this->assertNotContains($next[0]['id'], array_column($batch, 'id'));
    }

    public function test_payload_budget_leaves_the_next_event_pending_instead_of_exceeding_the_batch(): void
    {
        $inbox = new BetfairOddsInbox;
        $event = $this->event() + ['padding' => str_repeat('x', 1000)];
        foreach (['one', 'two', 'three'] as $id) {
            $inbox->append('football', 'prematch', $id, $event, 10, microtime(true));
        }
        $budget = strlen(json_encode($inbox->next('football')['event'], JSON_THROW_ON_ERROR));

        $batch = $inbox->nextBatch('football', limit: 100, distinctSequences: true, maxPayloadBytes: $budget);

        $this->assertCount(1, $batch);
        $this->assertSame('one', $batch[0]['id']);
        $this->assertLessThanOrEqual($budget, $batch[0]['batch_bytes']);
        $inbox->acknowledge('football', $batch[0]['receipt']);
        $next = $inbox->nextBatch('football', limit: 100, distinctSequences: true, maxPayloadBytes: $budget);
        $this->assertSame('two', $next[0]['id']);
        $this->assertCount(1, $next);
        $this->assertTrue($inbox->hasPending('football'));
    }

    public function test_one_event_larger_than_the_soft_payload_budget_can_still_make_progress(): void
    {
        $inbox = new BetfairOddsInbox;
        $event = $this->event() + ['padding' => str_repeat('x', 1000)];
        $inbox->append('football', 'prematch', 'large', $event, 1, microtime(true));

        $batch = $inbox->nextBatch('football', maxPayloadBytes: 10);

        $this->assertCount(1, $batch);
        $this->assertSame($event['padding'], $batch[0]['event']['padding']);
        $inbox->acknowledge('football', $batch[0]['receipt']);
        $this->assertFalse($inbox->hasPending('football'));
    }

    public function test_distinct_sequence_batches_preserve_each_events_order_and_feed(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(2.4), 10, 1000);
        $inbox->append('football', 'prematch', 'two', $this->event(2.2), 20, 1001);
        $inbox->append('football', 'prematch', 'one', $this->event(2.1), 30, 1002);
        $inbox->append('football', 'live', 'other', $this->event(), 40, 1003);
        $batch = $inbox->nextBatch('football', distinctSequences: true);
        $this->assertSame(['one', 'two'], array_column($batch, 'id'));
        $this->assertSame([10, 20], array_column($batch, 'sequence'));
        foreach ($batch as $record) {
            $inbox->acknowledge('football', $record['receipt']);
        }
        $next = $inbox->nextBatch('football', distinctSequences: true);
        $this->assertCount(1, $next);
        $this->assertSame('one', $next[0]['id']);
        $this->assertSame(30, $next[0]['sequence']);
        $this->assertSame(2.1, $next[0]['event']['markets'][0]['backOdds']);
    }

    public function test_distinct_sequence_drain_checkpoints_each_event_and_retries_only_busy_events(): void
    {
        $this->useRedis();
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 10, 1000);
        $inbox->append('football', 'prematch', 'two', $this->event(2.2), 20, 1001);
        Cache::store('redis')->put('Betfair:processed:football:prematch:two', 15, 86400);
        $listener = $this->mock(ListenBetfairOdds::class);
        $listener->shouldReceive('processingPhases')->andReturn([]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && array_keys($events) === ['one', 'two'])->andReturn(['two' => $this->event(2.2)]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && array_keys($events) === ['two'])->andReturn([]);
        $pending = app(BetfairPendingOdds::class);
        (new DrainBetfairOdds('football'))->handle($pending, $listener);
        $this->assertSame(10, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
        $this->assertSame(15, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
        $this->assertSame(2, $inbox->status('football')['pending_events']);
        (new DrainBetfairOdds('football'))->handle($pending, $listener);
        $this->assertSame(20, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
        $this->assertSame(0, $inbox->status('football')['pending_events']);
    }

    public function test_two_hundred_fifty_distinct_source_updates_are_written_in_bounded_batches(): void
    {
        $this->useRedis();
        $inbox = new BetfairOddsInbox;
        foreach (range(1, 250) as $sequence) {
            $inbox->append('football', 'prematch', 'event-'.$sequence, $this->event(), $sequence, 1000 + $sequence);
        }
        $listener = $this->mock(ListenBetfairOdds::class);
        $listener->shouldReceive('processingPhases')->andReturn([]);
        $listener->shouldReceive('processQueuedChanges')->times(25)->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && count($events) <= 10)->andReturn([]);
        $pending = app(BetfairPendingOdds::class);
        foreach (range(1, 25) as $batch) {
            (new DrainBetfairOdds('football'))->handle($pending, $listener);
            $this->assertSame(250 - $batch * 10, $inbox->status('football')['pending_events']);
        }
        foreach (range(1, 250) as $sequence) {
            $this->assertSame($sequence, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:event-'.$sequence));
        }
    }

    public function test_distinct_sequence_processor_skips_only_events_whose_own_cursor_has_advanced(): void
    {
        $this->useRedis();
        Cache::store('redis')->put('Betfair:processed:football:prematch:one', 15, 86400);
        Cache::store('redis')->put('Betfair:processed:football:prematch:two', 15, 86400);
        $listener = $this->mock(ListenBetfairOdds::class);
        $listener->shouldReceive('processingPhases')->andReturn([]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && array_keys($events) === ['two'])->andReturn([]);
        $processor = new ProcessBetfairOdds('football', 'prematch', ['one' => $this->event(), 'two' => $this->event(2.2)], 10, 1000, true, ['one' => 10, 'two' => 20]);
        $processor->handle($listener);
        $this->assertTrue($processor->completed);
        $this->assertSame(15, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
        $this->assertSame(20, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
    }

    public function test_other_feed_payloads_are_not_prepared_while_packing_a_batch(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 1, 1000);
        $inbox->append('football', 'live', 'two', $this->event(), 2, 1000);
        $inbox->append('football', 'prematch', 'three', $this->event(), 3, 1000);
        $other = $this->root.'/football/'.sprintf('%020d', 2).'-'.hash('sha256', 'live|two');
        $payload = file_get_contents($other.'/record.gz');
        file_put_contents($other.'/record.gz', 'not a compressed payload');

        $batch = $inbox->nextBatch('football', distinctSequences: true);

        $this->assertSame(['one', 'three'], array_column($batch, 'id'));
        $this->assertDirectoryDoesNotExist($other.'/parts');
        $this->assertDirectoryDoesNotExist($other.'/preparing');
        foreach ($batch as $record) {
            $inbox->acknowledge('football', $record['receipt']);
        }
        file_put_contents($other.'/record.gz', $payload);
        $this->assertSame('two', $inbox->next('football')['id']);
    }

    public function test_legacy_metadata_without_feed_still_processes_normally(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 1, 1000);
        $path = $this->root.'/football/'.sprintf('%020d', 1).'-'.hash('sha256', 'prematch|one').'/meta.json';
        $meta = json_decode(file_get_contents($path), true);
        unset($meta['feed']);
        file_put_contents($path, json_encode($meta));
        $this->assertSame('one', $inbox->nextBatch('football', distinctSequences: true)[0]['id']);
    }

    public function test_interleaved_live_and_prematch_heads_are_packed_without_mixing_feeds_or_dropping_deliveries(): void
    {
        $inbox = new BetfairOddsInbox;
        foreach (range(1, 3) as $sequence) {
            $inbox->append('football', 'prematch', 'event-'.$sequence, $this->event(), $sequence * 2, 1000 + $sequence);
            $inbox->append('football', 'live', 'event-'.$sequence, $this->event(2.2), $sequence * 2 + 1, 1000 + $sequence);
        }
        $first = $inbox->nextBatch('football', limit: 100, distinctSequences: true);
        $this->assertSame(['prematch', 'prematch', 'prematch'], array_column($first, 'feed'));
        $this->assertSame([2, 4, 6], array_column($first, 'sequence'));
        foreach ($first as $record) {
            $inbox->acknowledge('football', $record['receipt']);
        }
        $second = $inbox->nextBatch('football', limit: 100, distinctSequences: true);
        $this->assertSame(['live', 'live', 'live'], array_column($second, 'feed'));
        $this->assertSame([3, 5, 7], array_column($second, 'sequence'));
        foreach ($second as $record) {
            $inbox->acknowledge('football', $record['receipt']);
        }
        $this->assertSame(0, $inbox->status('football')['pending_events']);
    }

    public function test_partial_history_and_complete_deliveries_share_a_batch_without_advancing_partial_cursors_early(): void
    {
        $this->useRedis();
        $inbox = new BetfairOddsInbox;
        $event = $this->event();
        $event['_odds_updates'] = ['m r 0' => array_map(static fn (int $i): array => ['backOdds' => 3 - $i / 10, 'observed_at' => 1000 + $i], range(0, 6))];
        $inbox->append('football', 'prematch', 'one', $event, 10, 1000);
        $inbox->append('football', 'prematch', 'two', $this->event(2.2), 20, 1001);
        $listener = $this->mock(ListenBetfairOdds::class);
        $listener->shouldReceive('processingPhases')->andReturn([]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && array_keys($events) === ['one', 'two'])->andReturn(['one' => $event]);
        $observed = [];
        $listener->shouldReceive('processQueuedChanges')->times(4)->withArgs(static fn (string $feed, array $events): bool => $feed === 'prematch' && array_keys($events) === ['one'])->andReturnUsing(function (string $feed, array $events) use (&$observed): array {
            array_push($observed, ...array_column($events['one']['_odds_updates']['m r 0'], 'backOdds'));

            return [];
        });
        $pending = app(BetfairPendingOdds::class);
        (new DrainBetfairOdds('football'))->handle($pending, $listener);
        $this->assertNull(Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
        $this->assertSame(20, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
        $this->assertSame(2, $inbox->status('football')['pending_events']);
        foreach (range(1, 4) as $chunk) {
            (new DrainBetfairOdds('football'))->handle($pending, $listener);
            if ($chunk < 4) {
                $this->assertNull(Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
            }
        }
        $this->assertEquals([3, 2.9, 2.8, 2.7, 2.6, 2.5, 2.4], $observed);
        $this->assertSame(10, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
        $this->assertSame(20, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
        $this->assertSame(0, $inbox->status('football')['pending_events']);
    }

    public function test_partial_history_chunks_are_not_grouped_with_other_deliveries(): void
    {
        $inbox = new BetfairOddsInbox;
        $event = $this->event();
        $event['_odds_updates'] = ['m r 0' => array_map(static fn (int $i): array => ['backOdds' => 3 - $i / 10, 'observed_at' => 1000 + $i], range(0, 6))];
        $inbox->append('football', 'prematch', 'one', $event, 10, 1000);
        $inbox->append('football', 'prematch', 'two', $this->event(), 10, 1000);
        $batch = $inbox->nextBatch('football');
        $this->assertCount(1, $batch);
        $this->assertFalse($batch[0]['advance_cursor']);
        $inbox->acknowledge('football', $batch[0]['receipt']);
        $next = $inbox->nextBatch('football');
        $this->assertCount(1, $next);
        $this->assertSame('two', $next[0]['id']);
        $this->assertTrue($next[0]['advance_cursor']);
    }

    public function test_a_partially_busy_batch_retries_only_unprocessed_events_without_dropping_receipts(): void
    {
        $this->useRedis();
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(), 10, 1000);
        $inbox->append('football', 'prematch', 'two', $this->event(2.2), 10, 1000);
        $listener = $this->mock(ListenBetfairOdds::class);
        $listener->shouldReceive('processingPhases')->andReturn([]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(function (string $feed, array $events): bool {
            return $feed === 'prematch' && array_keys($events) === ['one', 'two'];
        })->andReturn(['two' => $this->event(2.2)]);
        $listener->shouldReceive('processQueuedChanges')->once()->withArgs(function (string $feed, array $events): bool {
            return $feed === 'prematch' && array_keys($events) === ['two'];
        })->andReturn([]);
        $pending = app(BetfairPendingOdds::class);
        (new DrainBetfairOdds('football'))->handle($pending, $listener);
        $this->assertSame(2, $inbox->status('football')['pending_events']);
        $this->assertSame(10, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:one'));
        $this->assertNull(Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
        (new DrainBetfairOdds('football'))->handle($pending, $listener);
        $this->assertSame(0, $inbox->status('football')['pending_events']);
        $this->assertSame(10, (int) Cache::store('redis')->get('Betfair:processed:football:prematch:two'));
    }

    public function test_deliveries_survive_service_recreation_and_are_not_merged_in_the_receiver(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'one', $this->event(2.4), 1, 1000);
        $inbox->append('football', 'prematch', 'one', $this->event(2.3), 2, 1001);
        $restarted = new BetfairOddsInbox;
        $first = $restarted->next('football');
        $this->assertSame(1, $first['sequence']);
        $this->assertSame(2.4, $first['event']['markets'][0]['backOdds']);
        $this->assertSame($first, $restarted->next('football'));
        $restarted->acknowledge('football', $first['receipt']);
        $next = $restarted->next('football');
        $this->assertSame(2, $next['sequence']);
        $this->assertSame(2.3, $next['event']['markets'][0]['backOdds']);
        $this->assertSame(1001.0, $restarted->status('football')['oldest_ready_at']);
    }

    public function test_large_history_is_checkpointed_in_small_ordered_batches_without_dropping_points(): void
    {
        $event = $this->event();
        $points = [];
        for ($i = 0; $i < 7; $i++) {
            $points[] = ['backOdds' => 3 - $i / 10, 'layOdds' => 3.5, 'backSize' => 100 - $i, 'laySize' => 200, 'observed_at' => 1000 + $i];
        }
        $event['_odds_updates'] = ['m r 0' => $points];
        $inbox = new BetfairOddsInbox;
        $inbox->append('basketball', 'prematch', 'one', $event, 10, 1000);
        $observed = [];
        $flags = [];
        while ($record = $inbox->next('basketball')) {
            $batch = $record['event']['_odds_updates']['m r 0'];
            $this->assertLessThanOrEqual(2, count($batch));
            array_push($observed, ...$batch);
            $flags[] = $record['advance_cursor'];
            $this->assertEquals(end($batch)['backOdds'], $record['event']['markets'][0]['backOdds']);
            $inbox->acknowledge('basketball', $record['receipt']);
            $inbox = new BetfairOddsInbox;
        }
        $this->assertEquals($points, $observed);
        $this->assertSame([false, false, false, true], $flags);
        $this->assertFalse($inbox->hasPending('basketball'));
        $this->assertSame(0, $inbox->status('basketball')['compressed_bytes']);
    }

    public function test_repeated_delivery_is_idempotent_and_an_older_ack_does_not_remove_a_new_delivery(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('horseracing', 'horse_prematch', 'one', $this->event(), 1, 1000);
        $inbox->append('horseracing', 'horse_prematch', 'one', $this->event(), 1, 1000);
        $first = $inbox->next('horseracing');
        $inbox->append('horseracing', 'horse_prematch', 'one', $this->event(2.2), 2, 1001);
        $inbox->acknowledge('horseracing', $first['receipt']);
        $this->assertSame(2, $inbox->next('horseracing')['sequence']);
        $this->assertSame(1, $inbox->status('horseracing')['pending_events']);
    }

    public function test_terminal_changes_are_not_mixed_with_an_opening_book(): void
    {
        $inbox = new BetfairOddsInbox;
        $event = $this->event();
        $event['_next_event'] = ['win_market_status' => 'SUSPENDED', '_next_event' => $this->event(2.2) + ['_next_event' => ['removed' => true]]];
        $inbox->append('horseracing', 'horse_prematch', 'one', $event, 1, 1000);
        $statuses = [];
        while ($record = $inbox->next('horseracing')) {
            $statuses[] = $record['event']['removed'] ?? $record['event']['win_market_status'] ?? 'OPEN';
            $inbox->acknowledge('horseracing', $record['receipt']);
        }
        $this->assertSame(['OPEN', 'SUSPENDED', 'OPEN', true], $statuses);
    }

    public function test_a_full_legacy_sport_does_not_block_horse_deliveries_or_transport_heartbeat(): void
    {
        $this->useRedis();
        Bus::fake();
        config(['services.betfair_pending_max_events' => 1]);
        app(BetfairPendingOdds::class)->put('basketball', 'prematch', 'old', $this->event(), 1, 1000);
        Redis::set('Betfair:processing:sequence', 1);
        $listener = app(ListenBetfairOdds::class);
        (new ReflectionProperty($listener, 'connectionStartedAt'))->setValue($listener, 1234.5);
        $pending = ['prematch' => ['new' => $this->event() + []], 'horse_prematch' => ['race' => $this->event()]];
        $pending['prematch']['new']['sport'] = 'basketball';
        (new ReflectionMethod($listener, 'dispatchPendingChanges'))->invokeArgs($listener, [&$pending]);
        (new ReflectionMethod($listener, 'recordConnectionHeartbeat'))->invoke($listener, 2000.0);
        $this->assertSame([], $pending['prematch']);
        $this->assertSame([], $pending['horse_prematch']);
        $this->assertSame('connected', Cache::store('redis')->get('Betfair:racing:connection')['state']);
        $this->assertSame(2000, Cache::store('redis')->get('Betfair:racing:connection')['at']);
        $this->assertNotNull(app(BetfairOddsInbox::class)->next('horseracing'));
        $this->assertNotNull(app(BetfairOddsInbox::class)->next('basketball'));
        $this->assertTrue(app(BetfairPendingOdds::class)->hasLegacy('basketball'));
        Bus::assertDispatched(DrainBetfairOdds::class, fn ($job): bool => $job->sport === 'horseracing');
        Bus::assertDispatched(DrainBetfairOdds::class, fn ($job): bool => $job->sport === 'basketball');
    }

    public function test_processing_a_large_event_does_not_starve_another_event_or_reorder_its_own_updates(): void
    {
        $inbox = new BetfairOddsInbox;
        $event = $this->event();
        $event['_odds_updates'] = ['m r 0' => array_map(static fn (int $i): array => ['backOdds' => 3 - $i / 10, 'observed_at' => 1000 + $i], range(0, 6))];
        $inbox->append('football', 'prematch', 'one', $event, 1, 1000);
        $inbox->append('football', 'prematch', 'one', $this->event(1.8), 2, 1001);
        $inbox->append('football', 'prematch', 'two', $this->event(), 3, 1002);
        $first = $inbox->next('football');
        $inbox->acknowledge('football', $first['receipt']);
        $next = $inbox->next('football');
        $this->assertSame('two', $next['id']);
        $inbox->acknowledge('football', $next['receipt']);
        $next = $inbox->next('football');
        $this->assertSame('one', $next['id']);
        $this->assertSame(1, $next['sequence']);
    }

    public function test_corrupt_delivery_is_retained_and_does_not_prevent_another_sport_from_processing(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->import('basketball', 'prematch', 'one', 1, 1000, gzcompress('{'));
        $inbox->append('horseracing', 'horse_prematch', 'race', $this->event(), 2, 1001);
        try {
            $inbox->next('basketball');
            $this->fail('Corrupt payload must be retained, not acknowledged.');
        } catch (\JsonException) {
            $this->assertTrue($inbox->hasPending('basketball'));
        }
        $this->assertNotNull($inbox->next('horseracing'));
    }

    public function test_old_timer_completion_does_not_cancel_a_new_connections_timer(): void
    {
        $listener = new ListenBetfairOdds;
        $cancel = new ReflectionMethod($listener, 'cancelFlushTimer');
        $old = EventLoop::repeat(60, static function (): void {});
        $active = $old;
        $cancel->invokeArgs($listener, [&$active, $old]);
        $this->assertNull($active);
        $cancel->invokeArgs($listener, [&$active, $old]);
        $this->assertNull($active);
        $active = EventLoop::repeat(60, static function (): void {});
        $new = $active;
        try {
            $cancel->invokeArgs($listener, [&$active, $old]);
            $this->assertSame($new, $active);
            $this->assertTrue(EventLoop::isEnabled($new));
        } finally {
            $cancel->invokeArgs($listener, [&$active]);
        }
        $this->assertNull($active);
    }

    public function test_flush_reads_the_latest_unwritten_event_after_incoming_updates_arrive_between_writes(): void
    {
        $this->useRedis();
        Bus::fake([DrainBetfairOdds::class]);
        $listener = new ListenBetfairOdds;
        $method = new ReflectionMethod($listener, 'dispatchPendingChanges');
        $buffer = new ReflectionMethod($listener, 'bufferOddsEvent');
        $old = $buffer->invoke($listener, [], $this->event(2.4), 1000.0);
        $latest = $buffer->invoke($listener, $old, $this->event(2.2), 1001.0);
        $pending = ['prematch' => ['one' => $old, 'two' => $old]];
        $inbox = $this->mock(BetfairOddsInbox::class);
        $inbox->shouldReceive('append')->once()->with('football', 'prematch', 'one', $old, 1, 1000.0)->andReturnUsing(function () use (&$pending, $latest): void {
            $pending['prematch']['two'] = $latest;
        });
        $inbox->shouldReceive('append')->once()->with('football', 'prematch', 'two', $latest, 1, 1000.0)->andReturnNull();
        $method->invokeArgs($listener, [&$pending]);
        $this->assertSame([], $pending['prematch']);
        $this->assertSame([2.4, 2.2], array_column($latest['_odds_updates']['m r 0'], 'backOdds'));
        Bus::assertDispatched(DrainBetfairOdds::class);
    }

    public function test_reentrant_flush_keeps_new_updates_until_their_own_delivery_is_persisted(): void
    {
        $this->useRedis();
        Bus::fake([DrainBetfairOdds::class]);
        $listener = new ListenBetfairOdds;
        $method = new ReflectionMethod($listener, 'dispatchPendingChanges');
        $old = $this->event(2.4);
        $new = $this->event(2.2);
        $pending = ['prematch' => ['one' => $old]];
        $inbox = $this->mock(BetfairOddsInbox::class);
        $inbox->shouldReceive('append')->once()->with('football', 'prematch', 'one', $old, 1, \Mockery::type('float'))->andReturnUsing(function () use (&$pending, $new, $method, $listener): void {
            $pending['prematch']['one'] = $new;
            $method->invokeArgs($listener, [&$pending]);
        });
        $inbox->shouldReceive('append')->once()->with('football', 'prematch', 'one', $new, 2, \Mockery::type('float'))->andReturnNull();
        $method->invokeArgs($listener, [&$pending]);
        $this->assertSame($new, $pending['prematch']['one']);
        $method->invokeArgs($listener, [&$pending]);
        $this->assertSame([], $pending['prematch']);
        Bus::assertDispatched(DrainBetfairOdds::class);
    }

    public function test_failed_delivery_releases_flush_guard_and_retains_pending_data_for_retry(): void
    {
        $this->useRedis();
        Bus::fake([DrainBetfairOdds::class]);
        $listener = new ListenBetfairOdds;
        $method = new ReflectionMethod($listener, 'dispatchPendingChanges');
        $pending = ['prematch' => ['one' => $this->event()]];
        $inbox = $this->mock(BetfairOddsInbox::class);
        $inbox->shouldReceive('append')->once()->andThrow(new \RuntimeException('temporary journal error'));
        $inbox->shouldReceive('append')->once()->andReturnNull();
        try {
            $method->invokeArgs($listener, [&$pending]);
            $this->fail('The caller must see the failed delivery.');
        } catch (\RuntimeException $error) {
            $this->assertSame('temporary journal error', $error->getMessage());
        }
        $this->assertSame($this->event(), $pending['prematch']['one']);
        $method->invokeArgs($listener, [&$pending]);
        $this->assertSame([], $pending['prematch']);
        Bus::assertDispatched(DrainBetfairOdds::class);
    }

    public function test_watchdog_detects_stalled_connected_and_disconnected_transports_but_allows_reconnect_grace(): void
    {
        $this->useRedis();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time() - 181]);
        $this->artisan('betfair:transport-health')->assertExitCode(1);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time()]);
        $this->artisan('betfair:transport-health')->assertSuccessful();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => time() - 1000]);
        $this->artisan('betfair:transport-health')->assertExitCode(1);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => time()]);
        $this->artisan('betfair:transport-health')->assertSuccessful();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'waiting', 'at' => time() - 1000]);
        $this->artisan('betfair:transport-health')->assertSuccessful();
        $this->artisan('betfair:transport-health', ['--max-age' => 1])->assertExitCode(2);
    }
}
