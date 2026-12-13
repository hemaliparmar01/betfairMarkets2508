<?php

namespace App\Services;

use App\Http\Controllers\Users\Football\FootballController;
use App\Http\Controllers\Users\Football\FootballSyncController;
use Fiber;
use Generator;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Redis;
use WeakMap;

abstract class MatchRecordCache
{
    protected const PREFIX = 'Football';

    protected const SPORT = 'football';

    protected const CATALOG = 'Football:matches:catalog';

    protected const IDS = 'Football:matches:ids';

    protected const READY = 'Football:matches:individual';

    protected bool $preserveNewerProviderState = true;

    /** @var array<string, array<string, mixed>> */
    private array $mainReads = [];

    /** @var array<string, string> */
    private array $mainRawReads = [];

    /** @var WeakMap<Fiber, array<string, string>> */
    private WeakMap $fiberRawReads;

    /** @var array<string, float|int> */
    private array $writeMetrics = [];

    /** @return array<string, float|int> */
    public function writeMetrics(): array
    {
        return $this->writeMetrics;
    }

    private function measureWrite(string $phase, float $startedAt): void
    {
        $this->writeMetrics[$phase] = round(($this->writeMetrics[$phase] ?? 0) + (microtime(true) - $startedAt) * 1000, 1);
    }

    /** @var WeakMap<Fiber, array<string, array<string, mixed>>> */
    private WeakMap $fiberReads;

    public function __construct()
    {
        $this->fiberReads = new WeakMap;
        $this->fiberRawReads = new WeakMap;
    }

    protected function prefix(): string
    {
        return static::PREFIX;
    }

    protected function sport(): string
    {
        return static::SPORT;
    }

    protected function catalogKey(): string
    {
        return static::CATALOG;
    }

    protected function idsKey(): string
    {
        return static::IDS;
    }

    protected function readyKey(): string
    {
        return static::READY;
    }

    public function releaseReadSnapshot(): void
    {
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainReads = [];
            $this->mainRawReads = [];
        } else {
            unset($this->fiberReads[$fiber], $this->fiberRawReads[$fiber]);
        }
    }

    public function active(): bool
    {
        return (bool) config('services.'.$this->sport().'_match_cache')
            && Redis::get($this->readyKey()) === '1';
    }

    public function recordKey(string $key): string
    {
        return $this->prefix().':match:'.hash('sha256', $key);
    }

    /** @return array<string, array<string, mixed>> */
    private function catalog(): array
    {
        $rows = Redis::hgetall($this->catalogKey());
        $catalog = [];
        $expired = [];
        foreach ($rows as $key => $json) {
            $entry = json_decode($json, true);
            if (! is_array($entry) || ($entry['_expires_at'] ?? 0) <= time()) {
                $expired[] = [$key, $json];

                continue;
            }
            $catalog[$key] = $entry;
        }
        foreach ($expired as [$key, $json]) {
            $entry = json_decode($json, true) ?? [];
            Redis::eval('if redis.call("HGET", KEYS[1], ARGV[1]) == ARGV[2] then redis.call("HDEL", KEYS[1], ARGV[1]); redis.call("HDEL", KEYS[3], ARGV[1]); if redis.call("HGET", KEYS[2], ARGV[3]) == ARGV[1] then redis.call("HDEL", KEYS[2], ARGV[3]) end end; return 1',
                3, $this->catalogKey(), $this->idsKey(), $this->prefix().':matches:order', $key, $json, (string) ($entry['sportsApiPro_match_id'] ?? ''));
        }

        uasort($catalog, static fn (array $first, array $second): int => ($first['_cache_order'] ?? PHP_INT_MAX) <=> ($second['_cache_order'] ?? PHP_INT_MAX));

        return $catalog;
    }

    /** @param list<string> $keys
     * @return array<string, array<string, mixed>>
     */
    public function metadataForKeys(array $keys): array
    {
        $values = $keys === [] ? [] : Redis::hmget($this->catalogKey(), $keys);
        $entries = [];
        foreach ($keys as $position => $key) {
            $entry = json_decode($values[$position] ?? '', true);
            if (is_array($entry) && ($entry['_expires_at'] ?? 0) > time()) {
                $entries[$key] = $entry;
            }
        }

        return $entries;
    }

    /** @return Generator<string, array<string, mixed>> */
    public function identities(): Generator
    {
        $cursor = null;
        do {
            $scan = Redis::hscan($this->catalogKey(), $cursor, ['count' => 25]);
            if ($scan === false) {
                return;
            }
            [$cursor, $entries] = $scan;
            foreach ($entries as $key => $json) {
                $entry = json_decode($json, true);
                if (is_array($entry) && ($entry['_expires_at'] ?? 0) > time()) {
                    yield (string) $key => array_intersect_key($entry, array_flip(['unique_key', 'betfair_match_id', 'result_status', 'timestamp']));
                }
            }
        } while ((int) $cursor !== 0);
    }

    /** @return array<string, mixed> */
    public function index(bool $ordered = true): array
    {
        $matches = $this->catalog();
        $ids = [];
        $football = $this->sport() === 'football' ? app(FootballController::class) : null;
        foreach ($matches as $key => &$match) {
            if ($football !== null) {
                $match['_fixture_priority'] = $football->footballLeaguePriority(
                    (string) ($match['tournament'] ?? ''), $match['tournament_country'] ?? null,
                );
            }
            if (! empty($match['sportsApiPro_match_id'])) {
                $ids[(string) $match['sportsApiPro_match_id']] = $key;
            }
        }
        unset($match);
        $orders = [];
        foreach ($ordered ? ['competition', 'default', 'time'] : [] as $mode) {
            $ordered = $matches;
            uasort($ordered, static function (array $first, array $second) use ($mode, $football): int {
                $priority = $first['_fixture_priority'] <=> $second['_fixture_priority'];
                $time = (int) ($first['timestamp'] ?? 0) <=> (int) ($second['timestamp'] ?? 0);
                $competition = $mode === 'competition' && $priority === 0
                    ? strcmp((string) ($first['tournament_id'] ?? $first['tournament'] ?? ''), (string) ($second['tournament_id'] ?? $second['tournament'] ?? ''))
                    : 0;

                $liveComparison = $football !== null
                    ? (($second['result_status'] ?? null) === 'Live') <=> (($first['result_status'] ?? null) === 'Live')
                    : 0;

                return $liveComparison ?: ($mode === 'time' ? ($time ?: $priority) : ($priority ?: $competition ?: $time));
            });
            $orders[$mode] = array_keys($ordered);
        }

        return ['format' => 4, 'market_activity' => 1, 'statistics_schedule' => 2,
            'matches' => $matches, 'ids' => $ids, 'orders' => $orders];
    }

    /** @return array<string, array<string, mixed>> */
    public function read(?array $matchIds = null, ?array $matchKeys = null, ?array $snapshot = null): array
    {
        if (isset($snapshot['matches'])) {
            $catalog = $snapshot['matches'];
        } elseif ($matchKeys !== null || $matchIds !== null) {
            $keys = $matchKeys;
            if ($keys === null) {
                $keys = $matchIds === [] ? [] : array_values(array_filter(Redis::hmget($this->idsKey(), array_map('strval', $matchIds))));
            }
            $entries = $keys === [] ? [] : Redis::hmget($this->catalogKey(), $keys);
            $catalog = [];
            foreach ($keys as $position => $key) {
                $entry = json_decode($entries[$position] ?? '', true);
                if (is_array($entry) && ($entry['_expires_at'] ?? 0) > time()) {
                    $catalog[$key] = $entry;
                }
            }
        } else {
            $catalog = $this->catalog();
        }
        if ($matchKeys !== null) {
            $catalog = array_intersect_key($catalog, array_fill_keys($matchKeys, true));
        } elseif ($matchIds !== null) {
            $ids = array_fill_keys(array_map('strval', $matchIds), true);
            $catalog = array_filter($catalog, static fn (array $entry): bool => isset($ids[(string) ($entry['sportsApiPro_match_id'] ?? '')]));
        }
        $result = [];
        $rawReads = [];
        $rawBytes = 0;
        foreach (array_chunk(array_keys($catalog), 100) as $keys) {
            $values = Redis::mget(array_map(fn (string $key): string => $this->recordKey($key), $keys));
            foreach ($keys as $position => $key) {
                $match = json_decode($values[$position] ?? '', true);
                if (is_array($match) && $this->allowed($match)) {
                    $result[$key] = $match;
                    $bytes = strlen($values[$position]);
                    if (($matchKeys !== null || $matchIds !== null) && $rawBytes + $bytes <= 8388608) {
                        $rawReads[$key] = $values[$position];
                        $rawBytes += $bytes;
                    }
                } elseif (! is_array($match)) {
                    Redis::eval('if redis.call("EXISTS", KEYS[1]) == 0 then redis.call("HDEL", KEYS[2], ARGV[1]); redis.call("HDEL", KEYS[4], ARGV[1]); if redis.call("HGET", KEYS[3], ARGV[2]) == ARGV[1] then redis.call("HDEL", KEYS[3], ARGV[2]) end end; return 1',
                        4, $this->recordKey((string) $key), $this->catalogKey(), $this->idsKey(), $this->prefix().':matches:order', (string) $key, (string) ($catalog[$key]['sportsApiPro_match_id'] ?? ''));
                }
            }
        }
        $fiber = Fiber::getCurrent();
        if ($fiber === null) {
            $this->mainReads = $result;
            $this->mainRawReads = $rawReads;
        } else {
            $this->fiberReads[$fiber] = $result;
            $this->fiberRawReads[$fiber] = $rawReads;
        }

        return $result;
    }

    /**
     * Apply only fields changed by this writer, preserving concurrent updates.
     *
     * @param  array<string, mixed>  $before
     * @param  array<string, mixed>  $incoming
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function mergeChanges(array $before, array $incoming, array $current): array
    {
        foreach ($before as $field => $value) {
            if (! array_key_exists($field, $incoming) && ($current[$field] ?? null) === $value) {
                unset($current[$field]);
            }
        }
        foreach ($incoming as $field => $value) {
            if (array_key_exists($field, $before) && $value === $before[$field]) {
                continue;
            }
            $previous = $before[$field] ?? [];
            $latest = $current[$field] ?? [];
            if (is_array($value) && ($value === [] || ! array_is_list($value))
                && is_array($previous) && ($previous === [] || ! array_is_list($previous))
                && is_array($latest) && ($latest === [] || ! array_is_list($latest))) {
                $current[$field] = $this->mergeChanges($previous, $value, $latest);
            } else {
                $current[$field] = $value;
            }
        }

        return $current;
    }

    /** @return array<string, mixed> */
    protected function entry(string $key, array $match, string $encoded, int $expires): array
    {
        $fields = ['team1', 'team2', 'home_team_short_name', 'away_team_short_name', 'is_virtual', 'unique_key', 'sportsApiPro_match_id', 'betfair_match_id', 'timestamp', 'result_status', 'minutes_status',
            'current_period_start_timestamp', 'added_time', 'tournament', 'tournament_country', 'tournament_id',
            'tournament_logo', 'country_id', 'internal_backup', 'provider_lifecycle', 'pinnacle_drop_triggered',
            'pinnacle_market_shock_detected_at', 'home_score', 'away_score'];
        $entry = array_intersect_key($match, array_flip($fields));
        $entry['_fixture_cache_key'] = $key;
        $entry['_expires_at'] = $expires;
        $entry['_payload_bytes'] = strlen($encoded);
        $entry['_cache_updated_at'] = microtime(true);
        $entry['_fixture_priority'] = app(FootballController::class)->footballLeaguePriority(
            (string) ($match['tournament'] ?? ''), $match['tournament_country'] ?? null,
        );
        $version = hash('xxh3', $encoded);
        $entry['_fixture_source_version'] = ['odds' => $version, 'timeline' => $version];
        $entry['markets'] = [];
        $entry['bet365_prematch'] = array_intersect_key($match['bet365_prematch'] ?? [], array_flip(['favorite_side', 'favorite_odds']));
        $entry['_market_activity'] = prepareMatchOddsMonitoring($match, marketActivitySummary: true);
        [, , $entry['pinnacle_drop_triggered'], $entry['pinnacle_market_shock_detected_at']] = $entry['_market_activity'];
        if (! empty($match['statistics_requests'])) {
            $entry['_statistics_due_at'] = PHP_FLOAT_MAX;
            foreach (FootballSyncController::prematchStatisticsSections($match['result_status'] ?? null) as $section) {
                $attempt = $match['statistics_requests'][$section] ?? [];
                $entry['_statistics_due_at'] = min($entry['_statistics_due_at'], ($attempt['at'] ?? 0) + (($attempt['available'] ?? false) ? 1800 : 120));
            }
        }
        if (! empty($match['v6_stats']['next_poll_at'])) {
            $entry['_v6_next_poll_at'] = (int) $match['v6_stats']['next_poll_at'];
        }

        return $entry;
    }

    public function store(array $matches, int $ttlMinutes, bool $mergeLifecycle, ?array $existing = null): void
    {
        $this->writeMetrics = ['snapshot_reuses' => 0, 'record_reads' => 0, 'conflicts' => 0];
        $fiber = Fiber::getCurrent();
        $reads = $fiber === null ? $this->mainReads : ($this->fiberReads[$fiber] ?? []);
        $rawReads = $fiber === null ? $this->mainRawReads : ($this->fiberRawReads[$fiber] ?? []);
        $ttl = max(60, $ttlMinutes * 60);
        $unchanged = array_filter($matches, fn (array $match, string|int $key): bool => $match === ($existing[$key] ?? $reads[$key] ?? null)
            && $this->allowed($match), ARRAY_FILTER_USE_BOTH);
        foreach (array_chunk(array_keys($unchanged), 100) as $keys) {
            $results = Redis::pipeline(function ($pipeline) use ($keys, $ttl): void {
                foreach ($keys as $key) {
                    $pipeline->eval(<<<'LUA'
local entry = redis.call('HGET', KEYS[2], ARGV[1])
if not entry or redis.call('EXISTS', KEYS[1]) == 0 then return 0 end
local metadata = cjson.decode(entry)
metadata['_expires_at'] = tonumber(ARGV[2]) + tonumber(ARGV[3])
redis.call('EXPIRE', KEYS[1], ARGV[3])
redis.call('HSET', KEYS[2], ARGV[1], cjson.encode(metadata))
return 1
LUA, [$this->recordKey((string) $key), $this->catalogKey(), (string) $key, time(), $ttl], 2);
                }
            });
            foreach ($keys as $position => $key) {
                if ($results[$position]) {
                    unset($matches[$key]);
                }
            }
        }
        foreach ($matches as $key => $incoming) {
            $key = (string) $key;
            if (! $this->allowed($incoming)) {
                continue;
            }
            $before = $existing[$key] ?? $reads[$key] ?? [];
            $recordKey = $this->recordKey($key);
            $stored = false;
            for ($attempt = 0; $attempt < 5; $attempt++) {
                $startedAt = microtime(true);
                $reuseSnapshot = $attempt === 0 && isset($rawReads[$key]) && $before === ($reads[$key] ?? null);
                if ($reuseSnapshot) {
                    $raw = $rawReads[$key];
                    $current = $before;
                    $this->writeMetrics['snapshot_reuses']++;
                } else {
                    $raw = Redis::get($recordKey);
                    $current = json_decode($raw ?? '[]', true) ?? [];
                    $this->writeMetrics['record_reads']++;
                }
                $this->measureWrite('record_read_ms', $startedAt);
                $startedAt = microtime(true);
                $match = $current === [] || $reuseSnapshot ? $incoming : $this->mergeChanges($before, $incoming, $current);
                $verifiedRaceReopening = MatchBackup::canReopenRace($incoming, $current, $this->sport());
                if (($current['result_status'] ?? '') === 'Finished' && ($match['result_status'] ?? '') !== 'Finished' && ! $verifiedRaceReopening) {
                    $match = $current;
                }
                $incomingSequence = (int) ($incoming['provider_lifecycle']['sequence'] ?? 0);
                if ($this->preserveNewerProviderState && (($incomingSequence > 0 && (int) ($current['provider_lifecycle']['sequence'] ?? 0) > $incomingSequence)
                    || ((int) ($incoming['tennis_score_source_timestamp'] ?? 0) > 0
                        && (int) ($current['tennis_score_source_timestamp'] ?? 0) > (int) $incoming['tennis_score_source_timestamp'])
                    || (($current['result_status'] ?? '') === 'Live' && ($match['result_status'] ?? '') === 'Prematch'))) {
                    foreach (['result_status', 'minutes_status', 'home_score', 'away_score', 'current_period_start_timestamp', 'last_period_end_timestamp', 'added_time', 'timeline', 'provider_lifecycle', 'home_score_data', 'away_score_data', 'current_set', 'serving', 'first_to_serve', 'tennis_score_version', 'tennis_score_source_timestamp', 'tennis_points_source', 'sports_change_timestamp', 'websocket_change_timestamps'] as $field) {
                        if (array_key_exists($field, $current)) {
                            $match[$field] = $current[$field];
                        }
                    }
                }
                if ($mergeLifecycle) {
                    $match = MatchBackup::merge($match, $current, $this->sport());
                }
                if (($match['timeline'] ?? []) !== ($current['timeline'] ?? [])) {
                    $this->persistTimeline($match, $current);
                }
                $this->measureWrite('merge_ms', $startedAt);
                $startedAt = microtime(true);
                $encoded = json_encode($match, JSON_THROW_ON_ERROR);
                $this->measureWrite('encode_ms', $startedAt);
                $startedAt = microtime(true);
                $entry = json_encode($this->entry($key, $match, $encoded, time() + $ttl), JSON_THROW_ON_ERROR);
                $this->measureWrite('metadata_ms', $startedAt);
                $startedAt = microtime(true);
                $stored = (bool) Redis::eval(<<<'LUA'
local current = redis.call('GET', KEYS[1])
if (ARGV[1] == '0' and current) or (ARGV[1] == '1' and current ~= ARGV[2]) then return 0 end
local cleaned = redis.call('ZSCORE', KEYS[3], ARGV[4])
if cleaned and tonumber(cleaned) >= tonumber(ARGV[7]) then return 2 end
redis.call('SET', KEYS[1], ARGV[3], 'EX', ARGV[6])
local ordinal = redis.call('HGET', KEYS[5], ARGV[4])
if not ordinal then
    ordinal = tostring(redis.call('INCR', KEYS[6]))
    redis.call('HSET', KEYS[5], ARGV[4], ordinal)
end
local metadata = string.sub(ARGV[5], 1, -2)..',"_cache_order":'..ordinal..'}'
redis.call('HSET', KEYS[2], ARGV[4], metadata)
if ARGV[8] ~= '' then redis.call('HSET', KEYS[4], ARGV[8], ARGV[4]) end
return 1
LUA, 6, $recordKey, $this->catalogKey(), $this->prefix().':matches:cleaned', $this->idsKey(), $this->prefix().':matches:order', $this->prefix().':matches:order-sequence',
                    is_string($raw) ? '1' : '0', is_string($raw) ? $raw : '', $encoded, $key, $entry, $ttl, time(), (string) ($match['sportsApiPro_match_id'] ?? ''));
                $this->measureWrite('redis_cas_ms', $startedAt);
                if ($stored) {
                    if ($fiber === null) {
                        $this->mainReads[$key] = $match;
                        if (isset($rawReads[$key])) {
                            $this->mainRawReads[$key] = $encoded;
                        }
                    } else {
                        $this->fiberReads[$fiber] = array_replace($this->fiberReads[$fiber] ?? [], [$key => $match]);
                        if (isset($rawReads[$key])) {
                            $this->fiberRawReads[$fiber] = array_replace($this->fiberRawReads[$fiber] ?? [], [$key => $encoded]);
                        }
                    }
                    break;
                }
                $this->writeMetrics['conflicts']++;
            }
            if (! $stored) {
                throw new LockTimeoutException('Football match changed concurrently; retry required.');
            }
        }
    }

    public function removeCleaned(): void
    {
        foreach (Redis::zrangebyscore($this->prefix().':matches:cleaned', time(), '+inf') as $key) {
            $raw = Redis::get($this->recordKey((string) $key));
            $match = json_decode($raw ?? '[]', true) ?? [];
            Redis::eval(<<<'LUA'
local cleaned = redis.call('ZSCORE', KEYS[4], ARGV[1])
if not cleaned or tonumber(cleaned) < tonumber(ARGV[3]) then return 0 end
redis.call('DEL', KEYS[1])
redis.call('HDEL', KEYS[2], ARGV[1])
redis.call('HDEL', KEYS[5], ARGV[1])
if redis.call('HGET', KEYS[3], ARGV[2]) == ARGV[1] then redis.call('HDEL', KEYS[3], ARGV[2]) end
return 1
LUA, 5, $this->recordKey((string) $key), $this->catalogKey(), $this->idsKey(), $this->prefix().':matches:cleaned', $this->prefix().':matches:order',
                (string) $key, (string) ($match['sportsApiPro_match_id'] ?? ''), time());
        }
    }

    abstract protected function allowed(array $match): bool;

    protected function canonicalMatches(array $matches): array
    {
        return app(FootballSyncController::class)->mergeDuplicateMatches($matches);
    }

    protected function persistTimeline(array &$match, array $previous): void
    {
        app(FootballSyncController::class)->storeTimeline($match, frameType: 'normalize', previous: $previous);
    }

    /** @return array<string, int> */
    public function refreshMetadata(): int
    {
        $keys = array_keys($this->index(ordered: false)['matches']);
        $count = 0;
        foreach (array_chunk($keys, 25) as $batch) {
            $rawRecords = Redis::mget(array_map(fn (string $key): string => $this->recordKey($key), $batch));
            $metadata = $this->metadataForKeys($batch);
            foreach ($batch as $position => $key) {
                $raw = $rawRecords[$position];
                if (! is_string($raw) || ! isset($metadata[$key])) {
                    continue;
                }
                $match = json_decode($raw, true, flags: JSON_THROW_ON_ERROR);
                $entry = $this->entry($key, $match, $raw, (int) $metadata[$key]['_expires_at']);
                $entry['_cache_updated_at'] = $metadata[$key]['_cache_updated_at'] ?? $entry['_cache_updated_at'];
                $count += (int) Redis::eval(<<<'LUA'
if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
local ordinal = redis.call('HGET', KEYS[3], ARGV[2])
if not ordinal then
    ordinal = tostring(redis.call('INCR', KEYS[4]))
    redis.call('HSET', KEYS[3], ARGV[2], ordinal)
end
redis.call('HSET', KEYS[2], ARGV[2], string.sub(ARGV[3], 1, -2)..',"_cache_order":'..ordinal..'}')
return 1
LUA, 4, $this->recordKey($key), $this->catalogKey(), $this->prefix().':matches:order', $this->prefix().':matches:order-sequence', $raw, $key, json_encode($entry, JSON_THROW_ON_ERROR));
            }
            unset($rawRecords, $match, $raw, $entry);
        }

        return $count;
    }

    public function migrate(): array
    {
        if ($this->active()) {
            return ['matches' => count($this->catalog()), 'legacy_bytes' => 0];
        }
        $raw = Redis::get($this->prefix().':matches');
        $matches = json_decode($raw ?? '[]', true, flags: JSON_THROW_ON_ERROR);
        $matches = $this->canonicalMatches($matches);
        $matches = array_filter($matches, fn (array $match): bool => $this->allowed($match));
        $this->store($matches, 60, false, []);
        Redis::set($this->readyKey(), '1');

        return ['matches' => count($matches), 'legacy_bytes' => strlen($raw ?? '')];
    }
}
