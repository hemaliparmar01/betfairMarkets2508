<?php

namespace App\Console\Commands;

use App\Services\FootballMatchCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Redis;

class MigrateFootballMatchCache extends Command
{
    protected $signature = 'football:cache-migrate {--status : Show current cache state without migrating} {--match= : Inspect a SportsAPI Pro match ID} {--refresh-index : Refresh football index metadata while retaining cached data and TTL}';

    protected $description = 'Move the football snapshot to individual match records; run with football writers stopped';

    public function handle(FootballMatchCache $cache): int
    {
        if ($this->option('status')) {
            $this->info($cache->active() ? 'Individual football match records active' : 'Legacy football cache active');
            if (! $cache->active()) {
                return self::SUCCESS;
            }
            $index = $cache->index();
            $this->line('Retained matches: '.count($index['matches']));
            $this->line('Serialized match bytes: '.array_sum(array_column($index['matches'], '_payload_bytes')));
            $this->line('Index bytes: '.strlen(json_encode($index, JSON_THROW_ON_ERROR)));
            if ($id = $this->option('match')) {
                $matches = $cache->read([(string) $id]);
                foreach ($matches as $key => $match) {
                    $entry = $index['matches'][$key];
                    $this->line(json_encode([
                        'match_id' => $id, 'redis_key' => $cache->recordKey((string) $key),
                        'status' => $match['result_status'] ?? null,
                        'home_score' => $match['home_score'] ?? null, 'away_score' => $match['away_score'] ?? null,
                        'cache_updated_at_utc' => gmdate('Y-m-d H:i:s', (int) $entry['_cache_updated_at']),
                        'payload_bytes' => strlen(json_encode($match, JSON_THROW_ON_ERROR)),
                        'provider_sequence' => $match['provider_lifecycle']['sequence'] ?? null,
                    ], JSON_THROW_ON_ERROR));
                }
                if ($matches === []) {
                    $this->warn('Match record not found.');
                }
            }

            return self::SUCCESS;
        }
        if ($this->option('refresh-index')) {
            if (! $cache->active()) {
                return $this->refreshLegacyIndex();
            }
            $this->info('Refreshed metadata for '.$cache->refreshMetadata().' football records; payloads and TTL retained.');

            return self::SUCCESS;
        }
        $result = Cache::store('redis')->lock('Football:matches:write-lock', 600)->block(5, fn (): array => $cache->migrate());
        $this->info('Migrated '.$result['matches'].' football matches from '.$result['legacy_bytes'].' bytes.');

        return self::SUCCESS;
    }

    private function refreshLegacyIndex(): int
    {
        if (! config('services.football_fixture_index')) {
            $this->error('Legacy fixture indexing is disabled; no configuration or cache mode changed.');

            return self::FAILURE;
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $currentIndex = getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
            if (($currentIndex['market_activity_liquidity'] ?? null) === 1
                && array_all($currentIndex['matches'], static fn (array $match): bool => array_key_exists('_market_activity_books', $match))) {
                $this->info('Legacy liquidity index already current; no snapshot read or repair required.');

                return self::SUCCESS;
            }
            $raw = Redis::get('Football:matches');
            if (! is_string($raw) || strlen($raw) > 67108864) {
                $this->error('Legacy snapshot is missing or exceeds the 64 MiB repair limit; no data changed.');

                return self::FAILURE;
            }
            $matches = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
            if (! is_array($matches)) {
                $this->error('Invalid legacy snapshot; no data changed.');

                return self::FAILURE;
            }
            storeInRedis('Football:matches', $matches, mergeLifecycle: false, replace: true, expectedSnapshot: $raw);
            unset($raw, $matches);
            $index = getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
            if (($index['market_activity_liquidity'] ?? null) === 1
                && array_all($index['matches'], static fn (array $match): bool => array_key_exists('_market_activity_books', $match))) {
                $this->info('Refreshed legacy metadata for '.count($index['matches']).' football records; cache mode and TTL retained.');

                return self::SUCCESS;
            }
        }
        $this->error('Concurrent writers changed the snapshot during index repair; retry --refresh-index. No stale snapshot was applied.');

        return self::FAILURE;
    }
}
