<?php

namespace Tests\Feature;

use App\Services\BetfairOddsInbox;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Redis;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\TestCase;

class BetfairRetentionTest extends TestCase
{
    private string $root;

    protected function setUp(): void
    {
        parent::setUp();
        $socket = getenv('BFMARKETS_TEST_REDIS_SOCKET');
        if (! $socket) {
            $this->markTestSkipped('Requires a disposable Redis Unix socket.');
        }
        $this->assertStringStartsWith('/private/tmp/bfmarkets-sports-tests-', $socket);
        $this->root = '/private/tmp/bfmarkets-sports-tests-retention-'.bin2hex(random_bytes(8));
        $prefix = 'retention-'.bin2hex(random_bytes(8)).':';
        foreach (['default', 'cache'] as $connection) {
            config(['database.redis.'.$connection => ['url' => null, 'host' => $socket, 'port' => 0, 'database' => 0, 'password' => null, 'persistent' => false]]);
        }
        config(['database.redis.options.prefix' => $prefix, 'cache.prefix' => $prefix, 'cache.stores.redis.driver' => 'redis',
            'services.betfair_inbox_path' => $this->root, 'betfair_retention.enabled' => true, 'betfair_retention.pending_ttl_seconds' => 300]);
        Redis::purge();
        Redis::purge('cache');
        Cache::purge('redis');
        Http::preventStrayRequests();
    }

    protected function tearDown(): void
    {
        if (isset($this->root)) {
            File::deleteDirectory($this->root);
            File::deleteDirectory($this->root.'-expired');
        }
        parent::tearDown();
    }

    private function event(): array
    {
        return ['sport' => 'soccer', 'markets' => [['marketId' => 'm', 'runnerId' => 'r', 'backOdds' => 2.4, 'layOdds' => 2.5]]];
    }

    public function test_stale_inputs_are_quarantined_before_decode_while_fresh_inputs_and_fixtures_remain(): void
    {
        $inbox = new BetfairOddsInbox;
        Redis::set('Football:matches', 'protected-fixtures');
        $inbox->import('football', 'prematch', 'old', 1, time() - 600, gzcompress('{'));
        $inbox->append('football', 'prematch', 'fresh', $this->event(), 2, microtime(true));
        $batch = $inbox->nextBatch('football');
        $this->assertCount(1, $batch);
        $this->assertSame('fresh', $batch[0]['id']);
        $retired = glob($inbox->quarantineRoot().'/expired-football-*');
        $this->assertCount(1, $retired);
        $this->assertSame('{', gzuncompress(file_get_contents($retired[0].'/record.gz')));
        $this->assertSame('protected-fixtures', Redis::get('Football:matches'));
        $this->assertSame(1, $inbox->status('football')['pending_events']);
    }

    public function test_disabled_retention_keeps_old_deliveries_available(): void
    {
        config(['betfair_retention.enabled' => false]);
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'old', $this->event(), 1, time() - 600);
        $this->assertSame('old', $inbox->next('football')['id']);
        $this->assertDirectoryDoesNotExist($inbox->quarantineRoot());
    }

    public function test_sweep_defaults_to_read_only_and_respects_an_active_drain_lock(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'old', $this->event(), 1, time() - 600);
        $this->artisan('betfair:retention')->assertSuccessful();
        $this->assertSame(1, $inbox->status('football')['pending_events']);
        $lock = Cache::store('redis')->lock('Betfair:drain:football', 75);
        $this->assertTrue($lock->get());
        try {
            $this->artisan('betfair:retention', ['--apply' => true])->assertSuccessful();
            $this->assertSame(1, $inbox->status('football')['pending_events']);
        } finally {
            $lock->release();
        }
        $this->artisan('betfair:retention', ['--apply' => true])->assertSuccessful();
        $this->assertSame(0, $inbox->status('football')['pending_events']);
    }

    public function test_atomic_fresh_reset_retains_old_files_for_background_cleanup_and_protects_other_queues(): void
    {
        $queue = Queue::connection('sports-realtime');
        foreach (['realtime-football', 'ingest-horseracing', 'alerts', 'payments', 'default', 'sports-sync-prematch'] as $name) {
            $queue->pushRaw(json_encode(['job' => 'OldWork', 'data' => []], JSON_THROW_ON_ERROR), $name);
        }
        Redis::set('Football:matches', 'protected-fixtures');
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'old', $this->event(), 1, time() - 600);
        $this->artisan('betfair:pending', ['--fresh-start' => true, '--quarantine-inbox' => true, '--apply' => true])->assertFailed();
        $this->assertSame(1, $inbox->status('football')['pending_events']);
        $this->artisan('betfair:pending', ['--fresh-start' => true, '--quarantine-inbox' => true, '--apply' => true, '--workers-paused' => true])->assertSuccessful();
        $this->assertSame(0, $queue->size('realtime-football'));
        $this->assertSame(0, $queue->size('ingest-horseracing'));
        foreach (['alerts', 'payments', 'default', 'sports-sync-prematch'] as $name) {
            $this->assertSame(1, $queue->size($name));
        }
        $this->assertSame('protected-fixtures', Redis::get('Football:matches'));
        $this->assertFalse($inbox->hasPending('football'));
        $retired = glob($inbox->quarantineRoot().'/reset-football-*');
        $this->assertCount(1, $retired);
        $this->assertCount(1, glob($retired[0].'/*/record.gz'));
        $inbox->append('football', 'prematch', 'new', $this->event(), 2, microtime(true));
        $this->assertSame('new', $inbox->next('football')['id']);
    }

    public function test_quarantine_option_cannot_silently_modify_the_normal_inspection_command(): void
    {
        $this->artisan('betfair:pending', ['--quarantine-inbox' => true])->assertFailed();
    }

    public function test_sweep_examination_limit_is_enforced(): void
    {
        $inbox = new BetfairOddsInbox;
        foreach (['one', 'two', 'three'] as $id) {
            $inbox->append('football', 'prematch', $id, $this->event(), 1, time() - 600);
        }
        $result = $inbox->expireStale('football', true, 1, microtime(true) + 2);
        $this->assertSame(1, $result['examined']);
        $this->assertSame(1, $result['expired']);
        $this->assertSame(2, $inbox->status('football')['pending_events']);
    }

    public function test_expired_time_budget_never_moves_a_delivery(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'old', $this->event(), 1, time() - 600);
        $result = $inbox->expireStale('football', true, 100, microtime(true) - 1);
        $this->assertSame(0, $result['examined']);
        $this->assertSame(1, $inbox->status('football')['pending_events']);
    }

    public function test_memory_policy_is_read_only_until_apply_and_never_evicts_existing_keys(): void
    {
        $redis = Redis::connection(config('queue.connections.sports-realtime.connection', 'default'));
        $memory = $redis->info('memory');
        $oldLimit = (int) $memory['maxmemory'];
        $oldPolicy = $memory['maxmemory_policy'];
        Redis::set('payments:protected', 'keep');
        $this->artisan('betfair:retention', ['--memory-limit' => '268435456'])->assertSuccessful();
        $this->assertSame($oldLimit, (int) $redis->info('memory')['maxmemory']);
        try {
            $this->artisan('betfair:retention', ['--memory-limit' => '268435456', '--apply' => true])->assertSuccessful();
            $this->assertSame(268435456, (int) $redis->info('memory')['maxmemory']);
            $this->assertSame('noeviction', $redis->info('memory')['maxmemory_policy']);
            $this->assertSame('keep', Redis::get('payments:protected'));
        } finally {
            $redis->command('config', ['SET', 'maxmemory', (string) $oldLimit]);
            $redis->command('config', ['SET', 'maxmemory-policy', $oldPolicy]);
        }
    }

    public function test_status_reports_the_retention_policy_without_scanning_or_expiring_data(): void
    {
        $inbox = new BetfairOddsInbox;
        $inbox->append('football', 'prematch', 'old', $this->event(), 1, time() - 600);
        $output = new BufferedOutput;
        $this->assertSame(0, Artisan::call('betfair:retention', ['--status' => true], $output));
        $status = json_decode(trim($output->fetch()), true, flags: JSON_THROW_ON_ERROR);
        $this->assertTrue($status['enabled']);
        $this->assertSame(300, $status['pending_ttl_seconds']);
        $this->assertSame($inbox->quarantineRoot(), $status['quarantine_path']);
        $this->assertSame(1, $inbox->status('football')['pending_events']);
    }
}
