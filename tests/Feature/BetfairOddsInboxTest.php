<?php

namespace Tests\Feature;

use App\Console\Commands\ListenBetfairOdds;
use App\Jobs\DrainBetfairOdds;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairPendingOdds;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Redis;
use ReflectionMethod;
use ReflectionProperty;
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
        parent::tearDown();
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

    public function test_watchdog_only_suggests_restarting_a_stalled_previously_connected_transport(): void
    {
        $this->useRedis();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time() - 181]);
        $this->artisan('betfair:transport-health')->assertExitCode(1);
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => time()]);
        $this->artisan('betfair:transport-health')->assertSuccessful();
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => time() - 1000]);
        $this->artisan('betfair:transport-health')->assertSuccessful();
        $this->artisan('betfair:transport-health', ['--max-age' => 1])->assertExitCode(2);
    }
}
