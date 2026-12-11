<?php

namespace App\Http\Controllers\Users\HorseRacing;

use App\Events\HorseRacingSportsScoreUpdated;
use App\Http\Controllers\Controller;
use App\Jobs\PersistHorseRacingMatches;
use App\Jobs\PublishHorseRacingOdds;
use App\Models\HorseRacingMarket;
use App\Models\HorseRacingMatch;
use App\Services\HorseMatchedVolume;
use App\Services\HorseRacingMarketPressure;
use App\Services\HorseRacingOddsStream;
use App\Services\MarketActivityLiquidity;
use Carbon\Carbon;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HorseRacingSyncController extends Controller
{
    public function syncBetFairPrematchData(bool $includeMatches = true): array
    {
        $response = ApiCall('https://betfair-odds.com/betfair/v1/livemap', ['x-portal-apikey' => GetBetfairKey()], [
            'query' => ['feed' => 'horse_prematch'],
            'connect_timeout' => 5,
            'timeout' => 30,
            'raw_response' => true,
            'follow_redirects' => true,
        ], $apiDiagnostics);
        $data = json_decode($response['body'], true);
        if (! $response['successful'] || ! is_array($data['liveMap'] ?? null) || ($data['meta']['stale'] ?? true)) {
            Log::warning('HorseRacing snapshot unavailable; existing races retained', ['status' => $response['status'], 'api' => $apiDiagnostics]);

            return [];
        }
        unset($response);
        if ($this->mergeFreshSnapshot($data)) {
            try {
                Event::dispatch(new HorseRacingSportsScoreUpdated);
            } catch (Throwable $e) {
                Log::warning('HorseRacing recovery refresh broadcast failed', ['exception' => $e::class]);
            }
        }

        return $includeMatches ? (getInRedis('HorseRacing:matches') ?? []) : [];
    }

    /** @param array<string, mixed> $data */
    public function mergeFreshSnapshot(array $data): ?bool
    {
        if (! is_array($data['liveMap'] ?? null) || ($data['meta']['stale'] ?? true)) {
            return false;
        }
        $events = $data['liveMap'];
        foreach ($events as &$event) {
            unset($event['_verified_open_snapshot_at']);
            $status = $this->snapshotWinMarketStatus($event);
            if ($status !== null) {
                $event['win_market_status'] = $status;
            }
            if (($event['win_market_status'] ?? null) === 'OPEN'
                && ! empty($event['openTimestamp']) && Carbon::parse($event['openTimestamp'])->timestamp > time()) {
                $event['_verified_open_snapshot_at'] = microtime(true);
            }
        }
        unset($event);

        return $this->mergeBetfairWebSocketData($events, false, true);
    }

    /** @param array<string, mixed> $event */
    private function snapshotWinMarketStatus(array $event): ?string
    {
        $values = [$event['win_market_status'] ?? null, $event['market_status'] ?? null, $event['status'] ?? null];
        $hasValidWinQuote = false;
        foreach ($event['markets'] ?? [] as $runner) {
            if (($runner['marketType'] ?? '') !== 'WIN') {
                continue;
            }
            $values[] = $runner['market_status'] ?? $runner['status'] ?? null;
            $valid = ! empty($runner['runnerId']) && ! empty($runner['marketId']);
            foreach (['backOdds', 'layOdds', 'backSize', 'laySize'] as $field) {
                $value = $runner[$field] ?? null;
                $valid = $valid && is_numeric($value) && is_finite((float) $value)
                    && (float) $value >= 0;
            }
            $hasValidWinQuote = $hasValidWinQuote || ($valid && (float) $runner['backOdds'] > 1
                && (float) $runner['layOdds'] > 1 && (float) $runner['backSize'] + (float) $runner['laySize'] > 0);
        }
        $statuses = [];
        $unknown = false;
        foreach ($values as $value) {
            if ($value === null || $value === '') {
                continue;
            }
            if (! is_string($value) || ! in_array(strtoupper($value), ['OPEN', 'CLOSED', 'SUSPENDED'], true)) {
                $unknown = true;

                continue;
            }
            $statuses[] = strtoupper($value);
        }
        foreach (['CLOSED', 'SUSPENDED'] as $status) {
            if (in_array($status, $statuses, true)) {
                return $status;
            }
        }
        if ($unknown || ($event['removed'] ?? false)) {
            return null;
        }
        if (in_array('OPEN', $statuses, true)) {
            return 'OPEN';
        }

        // This provider's fresh livemap omits status fields; a complete WIN quote supplies snapshot evidence.
        return ($event['sport'] ?? '') === 'horse_racing' && $hasValidWinQuote ? 'OPEN' : null;
    }

    public function mergeBetfairWebSocketData(array $events, bool $isLive = false, bool $isSnapshot = false, bool $deferIfBusy = false, bool $deferPersistence = false): ?bool
    {

        $recordCache = sportsMatchRecordCache('HorseRacing:matches');
        if ($recordCache !== null && ($isSnapshot || count($events) > 25)) {
            $index = $isSnapshot ? $recordCache->index(ordered: false) : ['matches' => []];
            if ($isSnapshot && $index['matches'] === []) {
                foreach (HorseRacingMatch::query()->with('markets')->where(fn ($query) => $query->where('result_status', '!=', 'Finished')->orWhereIn('betfair_match_id', array_keys($events)))->lazyById(10) as $stored) {
                    $race = $stored->payload;
                    $race['markets'] = [];
                    foreach ($stored->markets as $selection) {
                        $runner = $selection->payload;
                        $race['markets'][$runner['marketId'].'_'.$runner['marketType']][$runner['runnerId'].'|'.($runner['handicap'] ?? 0)] = $runner;
                    }
                    $recordCache->store([$stored->unique_key => $race], 60, false, []);
                }
                $index = $recordCache->index(ordered: false);
            }
            if ($isSnapshot) {
                foreach ($index['matches'] as $race) {
                    if (($race['result_status'] ?? '') !== 'Finished' && ! array_key_exists((string) $race['betfair_match_id'], $events)) {
                        $events[(string) $race['betfair_match_id']] = ['snapshot_missing' => true];
                    }
                }
            }
            unset($index);
            $changed = false;
            foreach (array_chunk($events, 25, preserve_keys: true) as $batch) {
                $result = $this->mergeBetfairWebSocketData($batch, $isLive, false, $deferIfBusy, $deferPersistence);
                if ($result === null) {
                    return null;
                }
                $changed = $result || $changed;
            }

            return $changed;
        }

        $liveChanges = [];
        $result = withRedisLock('HorseRacing:matches', function () use ($events, $isSnapshot, $recordCache, $deferPersistence, &$liveChanges): bool {
            if ($recordCache !== null && ! $isSnapshot) {
                $keys = array_map(static fn (string|int $id): string => 'horseracing|'.$id, array_keys($events));
                $index = ['matches' => $recordCache->metadataForKeys($keys)];
            } else {
                $index = getInRedis('HorseRacing:matches', fixtureIndex: true);
                $keys = $index === null ? null : array_values(array_intersect_key(array_column($index['matches'], '_fixture_cache_key', 'betfair_match_id'), $events));
            }
            $matches = getInRedis('HorseRacing:matches', readOnly: true, matchKeys: $keys, snapshot: $index) ?? [];
            $cachedSnapshot = $matches;
            $known = array_column($matches, 'betfair_match_id');
            $missing = array_diff(array_keys($events), $known);
            $query = HorseRacingMatch::query()->with('markets');
            if ($matches === [] && $isSnapshot) {
                $stored = $query->where('result_status', '!=', 'Finished')->orWhereIn('betfair_match_id', array_keys($events))->get();
            } else {
                $stored = $missing === [] ? collect() : $query->whereIn('betfair_match_id', $missing)->lazyById(10);
            }
            foreach ($stored as $record) {
                $race = $record->payload;
                $race['markets'] = [];
                foreach ($record->markets as $selection) {
                    $runner = $selection->payload;
                    $race['markets'][$runner['marketId'].'_'.$runner['marketType']][$runner['runnerId'].'|'.($runner['handicap'] ?? 0)] = $runner;
                }
                $matches[$record->unique_key] = $race;
            }
            $changed = [];
            $now = microtime(true);
            if ($isSnapshot) {
                foreach ($matches as $race) {
                    if (($race['result_status'] ?? '') !== 'Finished' && ! array_key_exists((string) $race['betfair_match_id'], $events)) {
                        $events[(string) $race['betfair_match_id']] = ['snapshot_missing' => true];
                    }
                }
            }
            $continuityHealth = [];
            foreach ($events as $raceId => $event) {
                $key = 'horseracing|'.$raceId;
                $before = $matches[$key] ?? null;
                $terminal = ($event['removed'] ?? false) || ($event['win_market_status'] ?? '') === 'CLOSED';
                if ($terminal && isset($event['_received_at'])
                    && (float) ($before['_verified_open_snapshot_at'] ?? 0) > (float) $event['_received_at']) {
                    continue;
                }
                $verifiedReopening = ($event['win_market_status'] ?? null) === 'OPEN'
                    && (float) ($event['_verified_open_snapshot_at'] ?? 0) >= $now - 30
                    && ! empty($event['openTimestamp']) && Carbon::parse($event['openTimestamp'])->timestamp > $now;
                if (($before['result_status'] ?? null) === 'Finished' && ! $verifiedReopening) {
                    continue;
                }
                if ($event['snapshot_missing'] ?? false) {
                    if ($before !== null && ($before['feed_available'] ?? true)) {
                        $matches[$key]['feed_available'] = false;
                        $changed[$key] = $matches[$key];
                    }

                    continue;
                }
                if (($event['removed'] ?? false) === true || ($event['win_market_status'] ?? null) === 'CLOSED') {
                    if ($before !== null) {
                        $matches[$key]['result_status'] = 'Finished';
                        $matches[$key]['minutes_status'] = 'Finished';
                        $matches[$key]['feed_available'] = false;
                        $changed[$key] = $matches[$key];
                    }

                    continue;
                }
                if (($event['win_market_status'] ?? null) === 'SUSPENDED') {
                    if ($before !== null && ($before['market_status'] ?? '') !== 'SUSPENDED') {
                        $matches[$key]['market_status'] = 'SUSPENDED';
                        unset($matches[$key]['_matched_volume_history']);
                        foreach ($matches[$key]['markets'] ?? [] as $marketKey => $selections) {
                            foreach ($selections as $selectionKey => $selection) {
                                unset($matches[$key]['markets'][$marketKey][$selectionKey]['_estimated_pressure']);
                            }
                        }
                        $changed[$key] = $matches[$key];
                    }

                    continue;
                }
                if (($event['sport'] ?? '') !== 'horse_racing' || empty($event['openTimestamp']) || ! is_array($event['markets'] ?? null)) {
                    continue;
                }
                $race = array_replace($before ?? [], ['unique_key' => $key, 'betfair_match_id' => (string) $raceId,
                    'team1' => $event['team1'] ?? $before['team1'] ?? '', 'team2' => $event['team2'] ?? $before['team2'] ?? '',
                    'tournament' => $event['tournament'] ?? $before['tournament'] ?? '', 'timestamp' => Carbon::parse($event['openTimestamp'])->timestamp,
                    'result_status' => 'Prematch', 'minutes_status' => 'Prematch', 'feed_available' => true, 'market_status' => $event['win_market_status'] ?? 'OPEN']);
                if ($verifiedReopening) {
                    $race['_verified_open_snapshot_at'] = $event['_verified_open_snapshot_at'];
                }
                $country = data_get($event, 'country.name') ?? data_get($event, 'country.code') ?? data_get($event, 'country.alpha2') ?? $event['country'] ?? $event['countryCode'] ?? $event['country_code'] ?? null;
                if (is_string($country) && trim($country) !== '') {
                    $race['country'] = trim($country);
                }
                if (! empty($event['status'])) {
                    $race['market_status'] = $event['status'];
                    if (($event['win_market_status'] ?? null) === 'CLOSED') {
                        $race['result_status'] = 'Finished';
                        $race['minutes_status'] = 'Finished';
                    }
                }
                $markets = [];
                $incomingBooks = [];
                $continuityByMarket = [];
                foreach ($event['markets'] as $quote) {
                    if (! isset($quote['marketId'], $quote['marketType'], $quote['runnerId'])) {
                        continue;
                    }
                    $incomingBooks[$quote['marketId'].'_'.$quote['marketType']][] = $quote;
                }
                foreach ($event['markets'] as $runner) {
                    if (! isset($runner['marketId'], $runner['runnerId'], $runner['marketType']) || ! in_array($runner['marketType'], ['WIN', 'PLACE', 'EACH_WAY'], true)) {
                        continue;
                    }
                    $marketKey = $runner['marketId'].'_'.$runner['marketType'];
                    $selectionKey = $runner['runnerId'].'|'.($runner['handicap'] ?? 0);
                    $previous = $before['markets'][$marketKey][$selectionKey] ?? [];
                    $quote = $runner;
                    $quote['matched'] ??= null;
                    $runner['matched'] = $quote['matched'];
                    $runner = array_replace($previous, $runner);
                    if (empty($quote['liquidity_session'])) {
                        unset($runner['liquidity_session'], $runner['liquidity_feed']);
                    }
                    $continuityByMarket[$marketKey] ??= MarketActivityLiquidity::continuity(
                        $incomingBooks[$marketKey], $before['markets'][$marketKey] ?? [], 'horse_prematch', $continuityHealth
                    );
                    $hasPreviousOpening = hasMeaningfulOpeningOdds($previous);
                    $runner = updateOddsMonitoring($runner, $previous, $now, true, continuity: $continuityByMarket[$marketKey]);
                    $runner['_estimated_pressure'] = HorseRacingMarketPressure::observe(
                        $quote + ['_observed_at' => $event['_received_at'] ?? $now], $previous['_estimated_pressure'] ?? [], $race, $now,
                        ! empty($quote['liquidity_session']) && $now < $race['timestamp']
                            ? ($continuityHealth['horse_prematch'] ??= racingFeedHealth('horse_prematch')) : []
                    );
                    $previous = $hasPreviousOpening ? $previous : [];
                    $current = $runner['currentBackOdds'];
                    $validQuote = $current > 1;
                    $runner['previousLayOdds'] = (float) ($previous['layOdds'] ?? $runner['layOdds'] ?? 0);
                    $runner['previousBackSize'] = (float) ($previous['backSize'] ?? $runner['backSize'] ?? 0);
                    $runner['currentBackOdds'] = $current;
                    $runner['odds_direction'] = $runner['initialBackOdds'] > 0 && $current > 0 ? ($current < $runner['initialBackOdds'] ? 'down' : ($current > $runner['initialBackOdds'] ? 'up' : 'same')) : 'same';
                    $runner['number'] = in_array($runner['marketType'], ['WIN', 'PLACE', 'EACH_WAY'], true) && preg_match('/^(\d+)\.\s*/', $runner['runner'] ?? '', $trap) ? (int) $trap[1] : ($previous['number'] ?? null);
                    $monitoring = ($runner['initialBackOdds'] ?? 0) > 1;
                    $movement = array_values(array_filter($previous['movementHistory'] ?? [], static fn (array $point): bool => $point['timestamp'] >= $now - 30));
                    if ($monitoring && $validQuote && ($previous === [] || $current !== (float) ($previous['currentBackOdds'] ?? 0))) {
                        $movement[] = ['timestamp' => $now, 'odds' => $current];
                    }
                    $runner['movementHistory'] = array_slice($movement, -8);
                    $runner['pressure_type'] = ! $validQuote ? 'neutral' : ($current < $runner['previousBackOdds'] ? 'back' : ($current > $runner['previousBackOdds'] ? 'lay' : 'neutral'));
                    $runner['pressure_amount'] = (float) ($runner['pressure_type'] === 'back' ? ($runner['backSize'] ?? 0) : ($runner['pressure_type'] === 'lay' ? ($runner['laySize'] ?? 0) : 0));
                    $runner['pressure_source'] = 'available_liquidity';

                    $recent = array_values(array_filter($previous['recentOddsHistory'] ?? [], static fn (array $point): bool => (float) $point['timestamp'] >= $now - 10));
                    if ($monitoring && $validQuote && ($previous === [] || $current !== (float) ($previous['currentBackOdds'] ?? 0))) {
                        $recent[] = ['timestamp' => $now, 'odds' => $current];
                    }
                    $runner['recentOddsHistory'] = array_slice($recent, -50);
                    $runner['prematch_drop_baseline_odds'] = $previous['prematch_drop_baseline_odds'] ?? null;
                    $runner['prematch_drop_triggered'] = (bool) ($previous['prematch_drop_triggered'] ?? false);
                    $snapshots = array_values(array_filter($previous['market_shock_snapshots'] ?? [], static fn (array $point): bool => (int) $point['timestamp'] >= (int) $now - 180));
                    if ($monitoring && $validQuote && ($snapshots === [] || (float) $snapshots[array_key_last($snapshots)]['odds'] !== $current)) {
                        $snapshots[] = ['timestamp' => (int) $now, 'odds' => $current];
                    }
                    $comparison = $snapshots === [] ? 0 : max(array_column($snapshots, 'odds'));
                    $threshold = $comparison >= 1.2 && $comparison < 2 ? 5 : ($comparison >= 2 && $comparison < 4 ? 8 : ($comparison >= 4 && $comparison <= 20 ? 12 : null));
                    $runner['market_shock_detected_at'] = $threshold !== null && $current > 0 && ($comparison - $current) / $comparison * 100 >= $threshold ? (int) $now : ($previous['market_shock_detected_at'] ?? null);
                    $runner['market_shock_snapshots'] = array_slice($snapshots, -7);
                    $markets[$marketKey][$selectionKey] = $runner;
                }
                foreach ($markets as &$runners) {
                    $liquidity = array_sum(array_map(static fn (array $runner): float => (float) ($runner['backSize'] ?? 0) + (float) ($runner['laySize'] ?? 0), $runners));
                    foreach ($runners as &$runner) {
                        $baseline = (float) ($runner['prematch_drop_baseline_odds'] ?? 0);
                        if ($baseline <= 0 && $liquidity >= 1000 && ($runner['initialBackOdds'] ?? 0) > 1) {
                            $baseline = $runner['initialBackOdds'];
                            $runner['prematch_drop_baseline_odds'] = $baseline;
                        }
                        $runner['prematch_drop_triggered'] = $runner['prematch_drop_triggered'] || ($baseline > 0 && $runner['currentBackOdds'] > 0 && ($baseline - $runner['currentBackOdds']) / $baseline * 100 >= 1);
                    }
                    unset($runner);
                }
                unset($runners);
                $race['market_indicators'] = [];
                foreach ($markets as $marketKey => $runners) {
                    $favorite = array_reduce($runners, static function (?array $favorite, array $runner): ?array {
                        return ($runner['initialBackOdds'] ?? 0) > 1 && $runner['currentBackOdds'] > 0 && ($favorite === null || $runner['currentBackOdds'] < $favorite['currentBackOdds']) ? $runner : $favorite;
                    }, null);
                    $recent = $favorite['recentOddsHistory'] ?? [];
                    $returns = [];
                    for ($index = 1; $index < count($recent); $index++) {
                        if ($recent[$index - 1]['odds'] > 0 && $recent[$index]['odds'] > 0) {
                            $returns[] = log($recent[$index]['odds'] / $recent[$index - 1]['odds']);
                        }
                    }
                    $mean = $returns === [] ? 0 : array_sum($returns) / count($returns);
                    $deviation = $returns === [] ? 0 : sqrt(array_sum(array_map(static fn (float $value): float => ($value - $mean) ** 2, $returns)) / count($returns)) * 100;
                    $race['market_indicators'][$marketKey] = ['favorite_id' => $favorite['runnerId'] ?? null, 'favorite_back_size' => $favorite['backSize'] ?? 0, 'volatility' => $deviation > 15 ? 'high' : ($deviation > 5 ? 'medium' : 'low'), 'volatility_percent' => $deviation];
                }
                $race['_matched_volume_history'] = [];
                foreach ($markets as $marketKey => $runners) {
                    $state = HorseMatchedVolume::observe($runners, $before['_matched_volume_history'][$marketKey] ?? [], (int) $race['timestamp'], (float) ($event['_received_at'] ?? $now), $now, $continuityHealth['horse_prematch'] ?? racingFeedHealth('horse_prematch'));
                    if ($state !== []) {
                        $race['_matched_volume_history'][$marketKey] = $state;
                    }
                }
                $race['markets'] = $markets;
                $race['_odds_received_at'] = (float) ($event['_received_at'] ?? $now);
                $race = prepareMatchOddsMonitoring($race, true);
                $race['data_sync_complete'] = isset($markets[$raceId.'_WIN']);
                if ($race !== $before) {
                    $matches[$key] = $race;
                    $changed[$key] = $race;
                }
            }
            if ($changed !== []) {
                foreach ($changed as $key => &$race) {
                    $race['_odds_version'] = (int) Redis::incr('HorseRacing:odds:version');
                    $matches[$key] = $race;
                }
                unset($race);
            }
            if ($changed !== [] || $stored->isNotEmpty()) {
                storeInRedis('HorseRacing:matches', $matches, 60, existingData: $cachedSnapshot);
            }
            if ($changed !== []) {
                $liveChanges = $changed;
                if (! $deferPersistence) {
                    $this->storeMatchesInDatabase($changed);
                }
            }

            return $changed !== [];
        }, $deferIfBusy ? 0 : 5);
        if ($liveChanges !== []) {
            if ($deferPersistence) {
                PersistHorseRacingMatches::markPending($liveChanges);
            }
            try {
                if ($deferPersistence) {
                    PublishHorseRacingOdds::markPending($liveChanges);
                } else {
                    app(HorseRacingOddsStream::class)->publish($liveChanges);
                }
            } catch (Throwable $error) {
                Log::warning('Horse Racing direct odds broadcast failed; snapshot recovery remains available.', ['exception' => $error::class]);
            }
        }

        return $result;
    }

    public function syncSportsApiProPrematchData(bool $includeMatches = true): array
    {
        return $this->syncSportsApiProLiveData(Carbon::now(getCurrentUserTimezone())->toDateString() === gmdate('Y-m-d') ? 'today' : 'tomorrow', $includeMatches);
    }

    public function syncSportsApiProLiveData(string $period = 'live', bool $includeMatches = true): array
    {
        if (! in_array($period, ['live', 'today', 'tomorrow'], true)) {
            return [];
        }
        $response = ApiCall("https://api.sportsapipro.com/v3/horse-racing/{$period}", ['x-api-key' => GetSportApiProKey()], [
            'connect_timeout' => 5,
            'timeout' => 25,
            'raw_response' => true,
            'follow_redirects' => true,
        ], $apiDiagnostics);
        $data = json_decode($response['body'], true);
        if (! $response['successful'] || ! is_array($data['leagues'] ?? null)) {
            Log::warning('Horse Racing SportsAPIPro metadata unavailable', ['status' => $response['status'], 'api' => $apiDiagnostics]);

            return [];
        }
        $changed = $this->mergeSportsRaceMetadata($data);
        if ($changed) {
            try {
                Event::dispatch(new HorseRacingSportsScoreUpdated);
            } catch (Throwable $e) {
                Log::warning('Horse Racing metadata refresh broadcast failed', ['exception' => $e::class]);
            }
        }

        return $includeMatches ? (getInRedis('HorseRacing:matches') ?? []) : [];
    }

    private function mergeSportsRaceMetadata(array $data): bool
    {
        $leagues = $data['leagues'];
        $normalize = static fn (string $name): string => preg_replace('/[^a-z0-9]/', '', strtolower(preg_replace('/\([^)]*\)|^\d+\.\s*/', '', $name)));
        $index = [];
        foreach ($leagues as $league) {
            $course = $normalize(basename(trim((string) ($league['league']['url'] ?? ''), '/')));
            if ($course === '') {
                continue;
            }
            $races = [];
            foreach ($league['events'] ?? [] as $horse) {
                $races[(int) ($horse['startTimestamp'] ?? 0)][$normalize($horse['homeTeam']['name'] ?? '')] = $horse;
            }
            foreach ($races as $timestamp => $horses) {
                $index[$course][] = ['timestamp' => $timestamp, 'horses' => $horses, 'league' => $league['league']];
            }
        }

        return withRedisLock('HorseRacing:matches', function () use ($index, $normalize): bool {
            $cache = sportsMatchRecordCache('HorseRacing:matches');
            $catalog = $cache?->index();
            $batches = $catalog === null ? [null] : array_chunk(array_keys($catalog['matches']), 10);
            $hasChanges = false;
            foreach ($batches as $keys) {
                $matches = getInRedis('HorseRacing:matches', readOnly: true, matchKeys: $keys, snapshot: $catalog) ?? [];
                $cachedSnapshot = $matches;
                $updated = [];
                foreach ($matches as $key => &$race) {
                    if (($race['result_status'] ?? '') === 'Finished') {
                        continue;
                    }
                    $marketKey = $race['betfair_match_id'].'_WIN';
                    $runners = $race['markets'][$marketKey] ?? [];
                    $names = array_unique(array_map(static fn (array $runner): string => $normalize($runner['runner']), $runners));
                    $candidates = array_values(array_filter($index[$normalize($race['team1'])] ?? [], static fn (array $candidate): bool => abs($candidate['timestamp'] - $race['timestamp']) <= 900 && count(array_intersect($names, array_keys($candidate['horses']))) >= 2));
                    if (count($candidates) !== 1) {
                        continue;
                    }
                    $before = $race;
                    $candidate = $candidates[0];
                    $race['sportsApiPro_match_id'] = $candidate['league']['leagueId'].'|'.$candidate['timestamp'];
                    $race['country'] = $candidate['league']['country'] ?? $race['country'] ?? null;
                    $race['race_name'] = $candidate['league']['name'] ?? $race['team2'];
                    foreach ($race['markets'] as &$selections) {
                        foreach ($selections as &$runner) {
                            $horse = $candidate['horses'][$normalize($runner['runner'])] ?? null;
                            if ($horse === null) {
                                continue;
                            }
                            $runner['sports_api_pro_runner_id'] = $horse['id'];
                            if (ctype_digit((string) ($horse['homeTeam']['shortName'] ?? ''))) {
                                $runner['number'] = (int) $horse['homeTeam']['shortName'];
                            }
                        }
                        unset($runner);
                    }
                    unset($selections);
                    $race['sports_status'] = array_values(array_unique(array_column($candidate['horses'], 'status')));
                    if ($candidate['timestamp'] <= time() && array_all($candidate['horses'], static fn (array $horse): bool => ($horse['status'] ?? '') === 'finished')) {
                        $race['result_status'] = 'Finished';
                        $race['minutes_status'] = 'Finished';
                        $race['feed_available'] = false;
                    }
                    if ($race !== $before) {
                        $updated[$key] = $race;
                    }
                }
                unset($race);
                if ($updated !== []) {
                    $this->storeMatchesInDatabase($updated);
                    storeInRedis('HorseRacing:matches', $matches, 60, existingData: $cachedSnapshot);
                }

                $hasChanges = $updated !== [] || $hasChanges;
                unset($matches, $cachedSnapshot, $updated);
            }

            return $hasChanges;
        });
    }

    public function storeMatchesInDatabase(array $matches): void
    {

        if (count($matches) > 10) {
            foreach (array_chunk($matches, 10, preserve_keys: true) as $batch) {
                $this->storeMatchesInDatabase($batch);
            }

            return;
        }
        $cleaned = array_fill_keys(Redis::zrangebyscore('HorseRacing:matches:cleaned', time(), '+inf'), true);
        if ($cleaned !== []) {
            $matches = array_filter($matches, static fn (array $match): bool => ! isset($cleaned[$match['unique_key']]));
        }
        $rows = [];
        $selections = [];
        $now = now();
        foreach ($matches as $match) {
            $payload = $match;
            unset($payload['markets'], $payload['_matched_volume_history']);
            $rows[] = ['unique_key' => $match['unique_key'], 'betfair_match_id' => $match['betfair_match_id'], 'sports_api_pro_match_id' => $match['sportsApiPro_match_id'] ?? null, 'team1' => $match['team1'], 'team2' => $match['team2'], 'tournament' => $match['tournament'], 'start_timestamp' => $match['timestamp'], 'result_status' => $match['result_status'], 'minutes_status' => $match['minutes_status'], 'data_sync_complete' => $match['data_sync_complete'], 'payload' => json_encode($payload, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now];
            foreach ($match['markets'] ?? [] as $runners) {
                foreach ($runners as $runner) {
                    $selection = hash('sha256', implode('|', [$match['unique_key'], $runner['marketId'], $runner['runnerId'], $runner['handicap'] ?? 0]));
                    $selections[] = ['selection_key' => $selection, 'horse_racing_match_unique_key' => $match['unique_key'], 'market_id' => $runner['marketId'], 'market_type' => $runner['marketType'], 'runner_id' => $runner['runnerId'], 'runner' => $runner['runner'], 'sort_priority' => $runner['sortPriority'] ?? null, 'handicap' => $runner['handicap'] ?? 0, 'previous_back_odds' => $runner['previousBackOdds'], 'current_back_odds' => $runner['currentBackOdds'], 'back_size' => $runner['backSize'] ?? 0, 'lay_odds' => $runner['layOdds'] ?? 0, 'lay_size' => $runner['laySize'] ?? 0, 'payload' => json_encode($runner, JSON_THROW_ON_ERROR), 'created_at' => $now, 'updated_at' => $now];
                }
            }
        }
        $keys = array_column($rows, 'unique_key');
        $verifiedReopenings = array_column(array_filter($matches, static fn (array $race): bool => ($race['result_status'] ?? '') === 'Prematch'
            && ($race['market_status'] ?? '') === 'OPEN' && (int) ($race['timestamp'] ?? 0) > time()
            && (float) ($race['_verified_open_snapshot_at'] ?? 0) >= microtime(true) - 30), 'unique_key');
        $frozen = HorseRacingMatch::query()->whereIn('unique_key', $keys)->whereNotIn('unique_key', $verifiedReopenings)->where('result_status', 'Finished')->pluck('unique_key')->all();
        $rows = array_values(array_filter($rows, static fn (array $row): bool => ! in_array($row['unique_key'], $frozen, true)));
        $selections = array_values(array_filter($selections, static fn (array $row): bool => ! in_array($row['horse_racing_match_unique_key'], $frozen, true)));
        foreach (array_chunk($rows, 50) as $chunk) {
            HorseRacingMatch::query()->upsert($chunk, ['unique_key'], array_diff(array_keys($chunk[0]), ['unique_key', 'created_at']));
        }
        if ($rows !== []) {
            $activeKeys = array_column($rows, 'unique_key');
            $incoming = array_column($selections, 'selection_key');
            HorseRacingMarket::query()->whereIn('horse_racing_match_unique_key', $activeKeys)->whereNotIn('selection_key', $incoming)->delete();
        }
        foreach (array_chunk($selections, 200) as $chunk) {
            HorseRacingMarket::query()->upsert($chunk, ['selection_key'], array_diff(array_keys($chunk[0]), ['selection_key', 'created_at']));
        }
    }
}
