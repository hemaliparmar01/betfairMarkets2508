<?php

namespace App\Console\Commands;

use App\Services\BetfairOddsInbox;
use App\Services\MarketActivityStream;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class MaintainBetfairStorage extends Command
{
    protected $signature = 'betfair:retention {--status : Read resource configuration without scanning inboxes} {--memory-limit= : Redis byte limit; requires --apply and preserves durable keys} {--apply : Quarantine expired pending deliveries} {--limit=5000 : Maximum examined deliveries per sport} {--seconds=10 : Total sweep time budget}';

    protected $description = 'Inspect Betfair retention safeguards or retire stale unprocessed odds with bounded work';

    public function handle(BetfairOddsInbox $inbox): int
    {
        if ($this->option('memory-limit') !== null) {
            $value = (string) $this->option('memory-limit');
            if (! ctype_digit($value) || (int) $value < 268435456) {
                $this->error('Redis memory limit must be an integer of at least 256MiB.');

                return self::FAILURE;
            }
            $redis = Redis::connection(config('queue.connections.sports-realtime.connection', 'default'));
            $memory = $redis->info('memory');
            $memory = $memory['Memory'] ?? $memory;
            $limit = (int) $value;
            $alreadyConfigured = (int) ($memory['maxmemory'] ?? 0) === $limit && ($memory['maxmemory_policy'] ?? '') === 'noeviction';
            if (! $alreadyConfigured && (int) ($memory['used_memory'] ?? 0) > $limit * 0.75) {
                $this->error('Refusing to reduce Redis memory headroom below 25%; existing keys retained.');

                return self::FAILURE;
            }
            if ($this->option('apply') && ! $alreadyConfigured) {
                $redis->command('config', ['SET', 'maxmemory-policy', 'noeviction']);
                $redis->command('config', ['SET', 'maxmemory', (string) $limit]);
            }
            $this->line(json_encode(['applied' => (bool) $this->option('apply'), 'maxmemory' => $limit, 'policy' => 'noeviction'], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if ($this->option('status')) {
            $redis = Redis::connection(config('queue.connections.sports-realtime.connection', 'default'));
            $memory = $redis->info('memory');
            $server = $redis->info('server');
            $memory = $memory['Memory'] ?? $memory;
            $server = $server['Server'] ?? $server;
            $directory = $redis->command('config', ['GET', 'dir']);
            $this->line(json_encode([
                'enabled' => (bool) config('betfair_retention.enabled', false),
                'pending_ttl_seconds' => (int) config('betfair_retention.pending_ttl_seconds', 300),
                'quarantine_grace_seconds' => (int) config('betfair_retention.quarantine_grace_seconds', 300),
                'quarantine_path' => $inbox->quarantineRoot(),
                'used_memory' => (int) ($memory['used_memory'] ?? 0),
                'maxmemory' => (int) ($memory['maxmemory'] ?? 0),
                'maxmemory_policy' => $memory['maxmemory_policy'] ?? null,
                'redis_config_file' => $server['config_file'] ?? null,
                'redis_directory' => $directory['dir'] ?? null,
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        if (! config('betfair_retention.enabled', false)) {
            $this->info('Betfair retention is disabled. Nothing expired.');

            return self::SUCCESS;
        }
        $limit = max(1, min(50000, (int) $this->option('limit')));
        $deadline = microtime(true) + max(1, min(30, (int) $this->option('seconds')));
        $sports = array_values(MarketActivityStream::SPORTS);
        $rotation = (int) floor(time() / 60) % count($sports);
        $sports = [...array_slice($sports, $rotation), ...array_slice($sports, 0, $rotation)];
        foreach ($sports as $sport) {
            if (microtime(true) >= $deadline) {
                break;
            }
            $lock = Cache::store('redis')->lock('Betfair:drain:'.$sport, 75);
            if (! $lock->get()) {
                continue;
            }
            try {
                $this->line(json_encode(['sport' => $sport] + $inbox->expireStale($sport, (bool) $this->option('apply'), $limit, $deadline), JSON_THROW_ON_ERROR));
            } finally {
                $lock->release();
            }
        }

        return self::SUCCESS;
    }
}
