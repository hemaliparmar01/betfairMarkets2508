<?php

namespace Tests\Feature;

use Amp\Websocket\Client\WebsocketConnection;
use App\Console\Commands\ListenBetfairOdds;
use App\Console\Commands\ListenSportsApiPro;
use App\Http\Controllers\Users\Football\FootballSyncController;
use App\Jobs\DrainBetfairOdds;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairOrderBook;
use App\Services\BetfairPendingOdds;
use App\Services\CustomerAuthService;
use App\Services\FootballMatchCache;
use Database\Factories\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class FootballMatchCacheTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('BFMARKETS_TEST_REDIS_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Requires a disposable Redis Unix socket.');
        }
        $this->assertStringStartsWith('/private/tmp/bfmarkets-sports-tests-', $socket);
        $prefix = 'match-cache-test-'.bin2hex(random_bytes(8)).':';
        foreach (['default', 'cache'] as $connection) {
            config(['database.redis.'.$connection => ['url' => null, 'host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'persistent' => false]]);
        }
        config(['services.football_match_cache' => true, 'database.redis.options.prefix' => $prefix,
            'cache.prefix' => $prefix, 'cache.stores.redis.driver' => 'redis']);
        Redis::purge();
        Redis::purge('cache');
        Cache::purge('redis');
        Bus::fake();
        Event::fake();
        Http::preventStrayRequests();
    }

    private function fixture(int $id): array
    {
        return ['unique_key' => 'match-'.$id, 'sportsApiPro_match_id' => $id,
            'team1' => 'Home '.$id, 'team2' => 'Away '.$id, 'timestamp' => time() - 600,
            'tournament' => 'Serie A', 'tournament_country' => 'Italy',
            'result_status' => 'Prematch', 'minutes_status' => 'Prematch',
            'home_score' => 0, 'away_score' => 0, 'markets' => []];
    }

    public function test_identity_scan_preserves_membership_without_returning_market_books_or_expired_entries(): void
    {
        $cache = $this->migrate();
        $fixtures = [];
        foreach (range(1, 60) as $id) {
            $fixtures['match-'.$id] = $this->fixture($id) + ['betfair_match_id' => (string) $id];
        }
        $cache->store($fixtures, 30, false);
        $expired = $cache->metadataForKeys(['match-1'])['match-1'];
        $expired['_expires_at'] = time() - 1;
        Redis::hset('Football:matches:catalog', 'match-1', json_encode($expired));

        $identities = iterator_to_array($cache->identities());

        $this->assertCount(61, $identities);
        $this->assertArrayNotHasKey('match-1', $identities);
        $this->assertSame(['unique_key' => 'match-60', 'timestamp' => $fixtures['match-60']['timestamp'], 'result_status' => 'Prematch', 'betfair_match_id' => '60'], $identities['match-60']);
    }

    public function test_receiver_inbox_worker_and_page_recover_across_disconnect_without_reusing_old_session_quotes(): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $root = '/private/tmp/bfmarkets-sports-tests-recovery-'.bin2hex(random_bytes(8));
        config(['services.betfair_inbox_path' => $root, 'betfair_retention.enabled' => false]);
        $cache = $this->migrate();
        $cache->store(['match-1' => array_replace($this->fixture(1), ['timestamp' => time() + 1200, 'betfair_match_id' => '456'])], 30, false);
        $listener = app(ListenBetfairOdds::class);
        $receive = function (float $session, float $odds) use ($listener): void {
            Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time(), 'session' => $session]);
            Cache::store('redis')->put('Betfair:racing:feed:prematch', ['state' => 'live', 'at' => time()]);
            $changed = ['456' => BetfairOrderBook::fromArray(['sport' => 'soccer', 'markets' => [
                ['marketId' => 'win', 'marketType' => 'MATCH_ODDS', 'runnerId' => 'home', 'runner' => 'Home 1', 'backOdds' => $odds, 'layOdds' => $odds + .02, 'backSize' => 100, 'laySize' => 600, 'matched' => 500],
                ['marketId' => 'win', 'marketType' => 'MATCH_ODDS', 'runnerId' => 'away', 'runner' => 'Away 1', 'backOdds' => 3.0, 'layOdds' => 3.1, 'backSize' => 100, 'laySize' => 600, 'matched' => 500],
            ]])];
            $pending = ['prematch' => []];
            (new \ReflectionMethod($listener, 'bufferChangedEvents'))->invokeArgs($listener, [&$changed, &$pending, 'prematch', $session]);
            (new \ReflectionMethod($listener, 'persistPendingChanges'))->invokeArgs($listener, [&$pending]);
            (new DrainBetfairOdds('football'))->handle(app(BetfairPendingOdds::class), $listener);
            $this->assertFalse(app(BetfairOddsInbox::class)->hasPending('football'));
        };
        $url = route('football.market-activity', ['_market_rows' => 1], false);
        try {
            $receive((float) time() - 10, 1.8);
            $first = $this->getJson($url)->assertJsonCount(1, 'data')->assertJsonPath('data.0.stale', false);
            $this->assertSame(1.8, $first->json('data.0.runners.0.back'));

            Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time() - 100, 'session' => time() - 10]);
            $this->getJson($url)->assertJsonPath('feed.state', 'disconnected')->assertJsonPath('data', [])->assertSee('data-market-waiting-fixtures');

            $receive((float) time() - 5, 1.7);
            $recovered = $this->getJson($url)->assertJsonPath('feed.state', 'live')->assertJsonCount(1, 'data')->assertJsonPath('data.0.stale', false);
            $this->assertSame(1.7, $recovered->json('data.0.runners.0.back'));
            $stored = $cache->read(matchKeys: ['match-1']);
            $runner = array_values($stored['match-1']['markets']['win_MATCH_ODDS'])[0];
            $this->assertSame(1.8, $runner['initialBackOdds']);
        } finally {
            File::deleteDirectory($root);
            File::deleteDirectory($root.'-expired');
        }
    }

    public function test_odds_batches_read_one_unsorted_catalog_without_skipping_any_matches(): void
    {
        $matches = [];
        $events = [];
        foreach (range(1, 60) as $id) {
            $matches['match-'.$id] = $this->fixture($id) + ['betfair_match_id' => (string) $id];
            $events[$id] = ['sport' => 'soccer', 'markets' => []];
        }
        $cache = \Mockery::mock(FootballMatchCache::class)->makePartial();
        $cache->shouldReceive('active')->andReturnTrue();
        $cache->shouldReceive('index')->once()->with(false)->andReturn(['matches' => $matches]);
        $readKeys = [];
        $cache->shouldReceive('read')->times(3)->andReturnUsing(function ($ids, $keys, $snapshot) use ($matches, &$readKeys): array {
            $this->assertSame($matches, $snapshot['matches']);
            $this->assertLessThanOrEqual(25, count($keys));
            array_push($readKeys, ...$keys);

            return array_intersect_key($matches, array_flip($keys));
        });
        $this->app->instance(FootballMatchCache::class, $cache);
        $listener = app(ListenBetfairOdds::class);

        $changed = (new \ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, $events, false);

        $this->assertFalse($changed);
        $this->assertSame(array_keys($matches), $readKeys);
        $this->assertArrayHasKey('fixture_index_ms', $listener->processingPhases());
    }

    public function test_multi_batch_odds_updates_keep_every_cache_and_persistence_snapshot(): void
    {
        $cache = $this->migrate();
        $matches = [];
        $events = [];
        foreach (range(1, 26) as $id) {
            $matches['match-'.$id] = $this->fixture($id) + ['betfair_match_id' => (string) $id];
            $events[$id] = ['sport' => 'soccer', 'markets' => [[
                'marketId' => 'market-'.$id, 'marketType' => 'MATCH_ODDS', 'runnerId' => 'home-'.$id,
                'runner' => 'Home '.$id, 'backOdds' => 2.4, 'layOdds' => 2.5, 'backSize' => 100, 'laySize' => 200,
            ]]];
        }
        $cache->store($matches, 30, false);
        $persisted = [];
        $controller = \Mockery::mock(FootballSyncController::class)->makePartial();
        $controller->shouldReceive('persistOddsSnapshots')->twice()->andReturnUsing(function (array $batch) use (&$persisted): void {
            $persisted += $batch;
        });
        $this->app->instance(FootballSyncController::class, $controller);
        $listener = app(ListenBetfairOdds::class);

        $changed = (new \ReflectionMethod($listener, 'updateFootballCache'))->invoke($listener, $events, false);

        $this->assertTrue($changed);
        $this->assertSame(array_keys($matches), array_keys($persisted));
        $stored = $cache->read(matchKeys: array_keys($matches));
        foreach ($matches as $key => $match) {
            $this->assertSame(json_encode($persisted[$key]['markets']), json_encode($stored[$key]['markets']));
            $runner = reset($stored[$key]['markets']);
            $this->assertSame(2.4, reset($runner)['currentBackOdds']);
        }
        foreach (['fixture_index_ms', 'record_read_ms', 'quote_merge_ms', 'database_write_ms', 'redis_write_ms'] as $phase) {
            $this->assertArrayHasKey($phase, $listener->processingPhases());
        }
    }

    public function test_alternative_total_rows_are_kept_by_websocket_ingestion_and_persisted_with_their_original_identity(): void
    {
        $cache = $this->migrate();
        $match = $this->fixture(123) + ['betfair_match_id' => '900'];
        $cache->store(['match-123' => $match], 30, false);
        $rows = [];
        foreach (['Over', 'Under'] as $side) {
            $rows[] = ['marketId' => 'alt-market', 'marketType' => 'ALT_TOTAL_GOALS', 'runnerId' => $side,
                'runner' => $side.' 3.5 Goals', 'handicap' => 0, 'backOdds' => 2.9, 'layOdds' => 3.0, 'backSize' => 100, 'laySize' => 200];
        }
        $listener = app(ListenBetfairOdds::class);
        $remaining = $listener->processQueuedChanges('prematch', ['900' => ['sport' => 'soccer', 'markets' => $rows]]);
        $this->assertSame([], $remaining);
        $stored = $cache->read(matchKeys: ['match-123'])['match-123'];
        $this->assertCount(2, $stored['markets']['alt-market_ALT_TOTAL_GOALS']);
        $this->assertDatabaseCount('football_markets', 2);
        $this->assertDatabaseHas('football_markets', ['market_type' => 'ALT_TOTAL_GOALS', 'runner' => 'Over 3.5 Goals', 'current_back_odds' => 2.9]);
    }

    private function migrate(): FootballMatchCache
    {
        Redis::setex('Football:matches', 3600, json_encode(['match-123' => $this->fixture(123), 'match-124' => $this->fixture(124)]));
        $cache = app(FootballMatchCache::class);
        $this->assertSame(2, $cache->migrate()['matches']);

        return $cache;
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_unlisted_betfair_competitions_survive_legacy_and_record_cache_writes(bool $indexed): void
    {
        $betfair = array_replace($this->fixture(201), ['betfair_match_id' => '900201', 'tournament' => 'Unlisted Regional Cup']);
        $sportsOnly = array_replace($this->fixture(202), ['tournament' => 'Unlisted Regional Cup']);
        config(['services.football_match_cache' => false, 'services.football_fixture_index' => $indexed]);

        storeInRedis('Football:matches', ['match-201' => $betfair, 'match-202' => $sportsOnly], mergeLifecycle: false);

        $this->assertSame(['match-201'], array_keys(getInRedis('Football:matches', readOnly: true)));
        config(['services.football_match_cache' => true]);
        $cache = app(FootballMatchCache::class);
        $this->assertSame(1, $cache->migrate()['matches']);
        $this->assertSame(['match-201'], array_keys($cache->index()['matches']));
        $cache->store(['match-201' => $betfair, 'match-202' => $sportsOnly], 10, false);
        $this->assertSame(['match-201'], array_keys($cache->read()));
    }

    public function test_migration_keeps_each_match_and_index_consistent_and_is_repeatable(): void
    {
        $cache = $this->migrate();
        $this->assertTrue($cache->active());
        $this->assertCount(2, $cache->index()['matches']);
        $this->assertSame(['match-123'], array_keys(getInRedis('Football:matches', readOnly: true, matchIds: [123])));
        $this->assertGreaterThan(0, Redis::ttl($cache->recordKey('match-123')));
        $this->assertSame(2, $cache->migrate()['matches']);
        $this->artisan('football:cache-migrate --status --match=123')->assertSuccessful();
    }

    public function test_live_score_updates_ignore_the_legacy_global_lock_and_persist_the_same_timeline(): void
    {
        $cache = $this->migrate();
        $legacy = Redis::get('Football:matches');
        $lock = Cache::store('redis')->lock('Football:matches:write-lock', 30);
        $this->assertTrue($lock->get());
        try {
            $listener = app(ListenSportsApiPro::class);
            $method = new \ReflectionMethod($listener, 'processSportsFrame');
            $config = (new \ReflectionClass($listener))->getConstant('SPORTS')['football'];
            $socket = \Mockery::mock(WebsocketConnection::class);
            $subscriptions = [];
            $data = [
                'id' => 123, 'status.code' => 6, 'status.type' => 'inprogress',
                'homeScore.current' => 1, 'changes.changeTimestamp' => time(),
                'time.currentPeriodStartTimestamp' => time() - 600,
            ];
            $method->invokeArgs($listener, ['football', $config, ['type' => 'update', 'channel' => 'match:123', 'data' => $data], $socket, &$subscriptions]);
        } finally {
            $lock->release();
        }

        $updated = getInRedis('Football:matches', readOnly: true, matchIds: [123])['match-123'];
        $this->assertSame('Live', $updated['result_status']);
        $this->assertSame(1, $updated['home_score']);
        $this->assertSame('Live', $cache->index()['matches']['match-123']['result_status']);
        $this->assertSame('Prematch', getInRedis('Football:matches', readOnly: true, matchIds: [124])['match-124']['result_status']);
        $this->assertSame($legacy, Redis::get('Football:matches'));
        $timeline = json_decode(DB::table('football_timeline')->where('match_id', '123')->value('timeline'), true);
        $this->assertSame($updated['timeline'], $timeline);
    }

    public function test_a_stale_statistics_writer_keeps_new_live_score_and_timeline(): void
    {
        $this->migrate();
        $before = getInRedis('Football:matches', readOnly: true, matchIds: [123]);
        $live = $before;
        $live['match-123']['result_status'] = 'Live';
        $live['match-123']['minutes_status'] = '1st half';
        $live['match-123']['home_score'] = 1;
        $live['match-123']['provider_lifecycle']['sequence'] = 20;
        storeInRedis('Football:matches', $live, 10, false, $before);
        $statistics = $before;
        $statistics['match-123']['prematch_statistics']['overview'] = ['venue' => 'Test venue'];
        storeInRedis('Football:matches', $statistics, 10, false, $before);
        storeInRedis('Football:matches', $before, 10, false, $before);

        $updated = getInRedis('Football:matches', readOnly: true, matchIds: [123])['match-123'];
        $this->assertSame('Live', $updated['result_status']);
        $this->assertSame(1, $updated['home_score']);
        $this->assertSame('Test venue', $updated['prematch_statistics']['overview']['venue']);
        $this->assertSame(20, $updated['provider_lifecycle']['sequence']);
    }

    public function test_concurrent_statistics_sections_merge_without_dropping_each_other(): void
    {
        $this->migrate();
        $before = getInRedis('Football:matches', readOnly: true, matchIds: [123]);
        $overview = $before;
        $overview['match-123']['prematch_statistics']['overview'] = ['venue' => 'Venue'];
        $form = $before;
        $form['match-123']['prematch_statistics']['pregame-form'] = ['rating' => 5];
        storeInRedis('Football:matches', $overview, 10, false, $before);
        storeInRedis('Football:matches', $form, 10, false, $before);
        $updated = getInRedis('Football:matches', readOnly: true, matchIds: [123])['match-123'];
        $this->assertSame('Venue', $updated['prematch_statistics']['overview']['venue']);
        $this->assertSame(5, $updated['prematch_statistics']['pregame-form']['rating']);
    }

    public function test_odds_write_reuses_the_read_snapshot_and_updates_index_metadata(): void
    {
        $cache = $this->migrate();
        $before = $cache->read(matchKeys: ['match-123']);
        $incoming = $before;
        $incoming['match-123']['home_score'] = 2;

        $cache->store($incoming, 10, false, $before);

        $this->assertSame(1, $cache->writeMetrics()['snapshot_reuses']);
        $this->assertSame(0, $cache->writeMetrics()['record_reads']);
        $this->assertSame(0, $cache->writeMetrics()['conflicts']);
        $this->assertSame(2, $cache->read(matchKeys: ['match-123'])['match-123']['home_score']);
        $this->assertSame(2, $cache->metadataForKeys(['match-123'])['match-123']['home_score']);
    }

    public function test_snapshot_write_retries_and_keeps_a_concurrent_writers_fields(): void
    {
        $cache = $this->migrate();
        $before = $cache->read(matchKeys: ['match-123']);
        $incoming = $before;
        $incoming['match-123']['prematch_statistics']['overview'] = ['venue' => 'Venue'];
        $concurrent = $before['match-123'];
        $concurrent['prematch_statistics']['pregame-form'] = ['rating' => 5];
        Redis::setex($cache->recordKey('match-123'), 600, json_encode($concurrent));

        $cache->store($incoming, 10, false, $before);

        $this->assertSame(1, $cache->writeMetrics()['snapshot_reuses']);
        $this->assertSame(1, $cache->writeMetrics()['record_reads']);
        $this->assertSame(1, $cache->writeMetrics()['conflicts']);
        $updated = $cache->read(matchKeys: ['match-123'])['match-123'];
        $this->assertSame('Venue', $updated['prematch_statistics']['overview']['venue']);
        $this->assertSame(5, $updated['prematch_statistics']['pregame-form']['rating']);
    }

    public function test_releasing_the_read_snapshot_requires_a_fresh_read_before_writing(): void
    {
        $cache = $this->migrate();
        $before = $cache->read(matchKeys: ['match-123']);
        $incoming = $before;
        $incoming['match-123']['home_score'] = 2;
        $cache->releaseReadSnapshot();

        $cache->store($incoming, 10, false, $before);

        $this->assertSame(0, $cache->writeMetrics()['snapshot_reuses']);
        $this->assertSame(1, $cache->writeMetrics()['record_reads']);
        $this->assertSame(2, $cache->read(matchKeys: ['match-123'])['match-123']['home_score']);
    }

    public function test_full_catalog_reads_do_not_retain_raw_copies_for_every_match(): void
    {
        $cache = $this->migrate();
        $before = $cache->read();
        $incoming = ['match-123' => array_replace($before['match-123'], ['home_score' => 2])];

        $cache->store($incoming, 10, false, $before);

        $this->assertSame(0, $cache->writeMetrics()['snapshot_reuses']);
        $this->assertSame(1, $cache->writeMetrics()['record_reads']);
        $this->assertSame(2, $cache->read(matchKeys: ['match-123'])['match-123']['home_score']);
    }

    public function test_large_targeted_reads_use_the_existing_write_path_without_retaining_large_raw_copies(): void
    {
        $cache = $this->migrate();
        $match = $this->fixture(123) + ['padding' => str_repeat('x', 8388608)];
        $cache->store(['match-123' => $match], 10, false);
        $before = $cache->read(matchKeys: ['match-123']);
        $incoming = $before;
        $incoming['match-123']['home_score'] = 2;

        $cache->store($incoming, 10, false, $before);

        $this->assertSame(0, $cache->writeMetrics()['snapshot_reuses']);
        $this->assertSame(1, $cache->writeMetrics()['record_reads']);
        $updated = $cache->read(matchKeys: ['match-123'])['match-123'];
        $this->assertSame($match['padding'], $updated['padding']);
        $this->assertSame(2, $updated['home_score']);
    }

    public function test_fiber_read_snapshots_survive_an_unrelated_main_context_read(): void
    {
        $cache = $this->migrate();
        $fiber = new \Fiber(function () use ($cache): void {
            $before = $cache->read(matchKeys: ['match-123']);
            \Fiber::suspend();
            $incoming = $before;
            $incoming['match-123']['home_score'] = 2;
            $cache->store($incoming, 10, false, $before);
            $this->assertSame(1, $cache->writeMetrics()['snapshot_reuses']);
            $this->assertSame(0, $cache->writeMetrics()['record_reads']);
            $cache->releaseReadSnapshot();
        });
        $fiber->start();
        $cache->read(matchKeys: ['match-124']);
        $fiber->resume();

        $this->assertTrue($fiber->isTerminated());
        $this->assertSame(2, $cache->read(matchKeys: ['match-123'])['match-123']['home_score']);
    }

    public function test_cleanup_removes_tombstoned_records_without_removing_other_matches(): void
    {
        $cache = $this->migrate();
        Redis::zadd('Football:matches:cleaned', time() + 600, 'match-123');
        $cache->removeCleaned();
        $this->assertNull(Redis::get($cache->recordKey('match-123')));
        $this->assertArrayNotHasKey('match-123', $cache->index()['matches']);
        $this->assertCount(1, getInRedis('Football:matches', readOnly: true));
        storeInRedis('Football:matches', ['match-123' => $this->fixture(123)], 10, false);
        $this->assertSame([], getInRedis('Football:matches', readOnly: true, matchIds: [123]));
    }

    public function test_expired_records_leave_the_index_and_do_not_return_legacy_prematch_data(): void
    {
        $cache = $this->migrate();
        Redis::del($cache->recordKey('match-123'));
        $this->assertSame([], getInRedis('Football:matches', readOnly: true, matchIds: [123]));
        $this->assertArrayNotHasKey('match-123', $cache->index()['matches']);
        $this->assertSame('Prematch', getInRedis('Football:matches', readOnly: true, matchIds: [124])['match-124']['result_status']);
    }

    public function test_refreshing_market_index_metadata_does_not_change_record_payload_or_expiry(): void
    {
        $cache = $this->migrate();
        $key = $cache->recordKey('match-123');
        $before = Redis::get($key);
        $expires = Redis::eval("return redis.call('PEXPIRETIME', KEYS[1])", 1, $key);
        $metadata = json_decode(Redis::hget('Football:matches:catalog', 'match-123'), true);
        unset($metadata['_market_activity_books']);
        Redis::hset('Football:matches:catalog', 'match-123', json_encode($metadata));

        $this->artisan('football:cache-migrate', ['--refresh-index' => true])->assertSuccessful();

        $after = json_decode(Redis::hget('Football:matches:catalog', 'match-123'), true);
        $this->assertArrayHasKey('_market_activity_books', $after);
        $this->assertSame($before, Redis::get($key));
        $this->assertSame($expires, Redis::eval("return redis.call('PEXPIRETIME', KEYS[1])", 1, $key));
        $this->assertSame($metadata['_expires_at'], $after['_expires_at']);
    }
}
