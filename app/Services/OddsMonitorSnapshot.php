<?php

namespace App\Services;

use App\Http\Controllers\Users\Football\FootballController;
use App\Jobs\ResolveOddsMonitorMatches;
use App\Models\FootballMatch;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class OddsMonitorSnapshot
{
    public const MARKETS = ['match', '0.5', '1.5', '2.5', '3.5', '4.5', 'btts'];

    public function __construct(private OddsMonitorDrops $drops) {}

    /** @return array<string, mixed> */
    public function snapshot(string $day, string $market, string $sort, string $timezone): array
    {
        $date = CarbonImmutable::now($timezone)->startOfDay()->addDays($day === 'tomorrow' ? 1 : 0);
        $health = Cache::store('redis')->get('Betfair:processing:football', []);
        $revision = Redis::get('OddsMonitor:revision');
        $key = 'OddsMonitor:snapshot:'.hash('sha256', json_encode([$date->toDateString(), $timezone, $market, $sort, $health['sequence'] ?? 0, $revision]));
        $result = Cache::store('redis')->get($key);
        if ($result === null) {
            $result = $this->build($date, $market, $sort, $timezone);
            $nextRemoval = $result['matches'] === [] ? PHP_INT_MAX : min(array_column($result['matches'], 'remove_at'));
            if ($nextRemoval - now()->timestamp > 1) {
                Cache::store('redis')->put($key, $result, 1);
            }
        }
        $result['matches'] = array_values(array_filter($result['matches'], static fn (array $match): bool => $match['remove_at'] > now()->timestamp));

        $result['server_time'] = (now()->getTimestampMs() / 1000);

        return $result;
    }

    /** @return array<string, mixed> */
    private function build(CarbonImmutable $date, string $market, string $sort, string $timezone): array
    {
        $start = $date->timestamp;
        $end = $date->addDay()->timestamp;
        $catalog = getInRedis('Football:matches', fixtureIndex: true);
        $entries = [];
        $database = FootballMatch::query()->whereBetween('start_timestamp', [$start, $end - 1])->whereNotNull('betfair_match_id')->get();
        foreach ($database as $row) {
            $entries[(string) $row->betfair_match_id] = array_replace($row->payload ?? [], ['unique_key' => $row->unique_key, 'team1' => $row->team1, 'team2' => $row->team2,
                'betfair_match_id' => $row->betfair_match_id, 'timestamp' => $row->start_timestamp, 'result_status' => $row->result_status, 'tournament' => $row->tournament]);
        }
        $cached = $catalog['matches'] ?? getInRedis('Football:matches', readOnly: true) ?? [];
        foreach ($cached as $key => $entry) {
            $at = (int) ($entry['timestamp'] ?? 0);
            $id = (string) ($entry['betfair_match_id'] ?? '');
            if ($id !== '' && $at >= $start && $at < $end) {
                $entries[$id] = array_replace($entry, ['unique_key' => $entry['unique_key'] ?? $key, '_from_cache' => true]);
            }
        }
        $entries = array_filter($entries, static fn (array $entry): bool => (int) ($entry['timestamp'] ?? 0) + 180 > now()->timestamp
            && ($entry['result_status'] ?? '') !== 'Finished' && ! MatchBackup::isHidden($entry, 'football', now()->timestamp));
        $positions = $this->drops->positions($start, $end);
        $payload = getInRedis('Pinnacle:drops', readOnly: true) ?? [];
        $recent = array_values(array_filter($payload['signals'] ?? $payload['alerts'] ?? [], static function (array $drop) use ($start, $end): bool {
            $at = $drop['starts'] ?? $drop['start'] ?? 0;
            $at = is_numeric($at) ? (int) $at : (int) strtotime((string) $at);
            if ($at > 100000000000) {
                $at = intdiv($at, 1000);
            }

            return OddsMonitorDrops::identity($drop) !== null && ($at === 0 || ($at >= $start && $at < $end && $at + 180 > now()->timestamp));
        }));
        $positions = $this->drops->merge($positions, $recent);
        $positionPayloads = array_values(array_map(static fn (array $position): array => json_decode($position['payload'], true), $positions));
        $mapped = $positionPayloads === [] ? [] : app(FootballController::class)->marketActivity(['alerts' => $positionPayloads, 'signals' => $payload['signals'] ?? $recent], true, true);
        $pin = [];
        $unmatched = [];
        foreach ($mapped as $drop) {
            $identity = OddsMonitorDrops::identity($drop);
            if ($identity === null) {
                continue;
            }
            if (empty($drop['bf_event_id'])) {
                $unmatched[$identity['pinnacle_event_id']] = $identity['pinnacle_event_id'];

                continue;
            }
            $position = $positions[$identity['position_key']] ?? null;
            if ($position === null || $identity['market'] !== $market) {
                continue;
            }
            $pin[(string) $drop['bf_event_id']][$identity['selection']] = ['from' => (float) $position['initial_odds'], 'current' => (float) $position['latest_odds'],
                'at' => (int) $position['latest_at'], 'revision' => $position['drop_id']];
        }
        if ($unmatched !== [] && config('services.sportsmeld.key')) {
            ResolveOddsMonitorMatches::dispatch(array_slice(array_values($unmatched), 0, 25));
        }
        $full = [];
        if ($catalog === null) {
            foreach ($cached as $row) {
                $full[(string) ($row['betfair_match_id'] ?? '')] = $row;
            }
        }
        $keys = $catalog === null ? [] : array_values(array_column(array_filter($entries, static fn (array $entry): bool => ! empty($entry['_from_cache'])), 'unique_key'));
        foreach (array_chunk($keys, 25) as $batch) {
            $rows = getInRedis('Football:matches', readOnly: true, matchKeys: $batch, snapshot: $catalog) ?? [];
            foreach ($rows as $row) {
                $full[(string) ($row['betfair_match_id'] ?? '')] = $row;
            }
            sportsMatchRecordCache('Football:matches', activeOnly: false)?->releaseReadSnapshot();
        }
        $type = $market === 'match' ? 'MATCH_ODDS' : ($market === 'btts' ? 'BOTH_TEAMS_TO_SCORE' : 'OVER_UNDER_'.(int) round((float) $market * 10));
        $missing = array_keys(array_diff_key($entries, $full));
        $dbMarkets = $missing === [] ? collect() : DB::table('football_markets')->whereIn('football_match_unique_key', array_column(array_intersect_key($entries, array_flip($missing)), 'unique_key'))
            ->whereIn('market_type', str_starts_with($type, 'OVER_UNDER_') ? [$type, 'ALT_TOTAL_GOALS'] : [$type])->get(['football_match_unique_key', 'market_id', 'payload'])->groupBy('football_match_unique_key');
        $priority = app(FootballController::class);
        $matches = [];
        foreach ($entries as $id => $entry) {
            $row = $full[$id] ?? $entry;
            $runners = [];
            if (isset($full[$id])) {
                foreach ($row['markets'] ?? [] as $book) {
                    array_push($runners, ...array_values($book));
                }
            } else {
                foreach ($dbMarkets->get($entry['unique_key'], collect()) as $runner) {
                    $runners[] = json_decode($runner->payload, true) ?? [];
                }
            }
            $runners = array_values(array_filter($runners, static fn (array $runner): bool => BetfairFootballTotals::matches($runner, $type)
                && ! in_array($runner['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)));
            $sides = $market === 'match' ? ['home', 'draw', 'away'] : ($market === 'btts' ? ['yes', 'no'] : ['over', 'under']);
            $cells = [];
            foreach ($sides as $side) {
                $candidates = array_values(array_filter($runners, fn (array $runner): bool => $this->selection($runner, $side, $entry)));
                $candidates = BetfairFootballTotals::preferDedicated($candidates, $type);
                $cells[$side] = ['betfair' => count($candidates) === 1 ? $this->quote($candidates[0]) : null, 'pinnacle' => $pin[$id][$side] ?? null];
            }
            $country = (string) ($entry['tournament_country'] ?? $entry['country'] ?? '');
            $league = (string) ($entry['tournament'] ?? '');
            $matches[] = ['id' => (string) $id, 'home' => (string) ($entry['team1'] ?? ''), 'away' => (string) ($entry['team2'] ?? ''),
                'league' => $league, 'country' => $country, 'league_key' => $country.'|'.$league, 'priority' => $priority->footballLeaguePriority($league, $country),
                'starts_at' => (int) $entry['timestamp'], 'remove_at' => (int) $entry['timestamp'] + 180,
                'time' => CarbonImmutable::createFromTimestamp((int) $entry['timestamp'], $timezone)->format('H:i'), 'cells' => $cells];
        }
        usort($matches, static fn (array $a, array $b): int => ($sort === 'time' ? ($a['starts_at'] <=> $b['starts_at']) : 0)
            ?: ($a['priority'] <=> $b['priority']) ?: ($sort === 'league' ? strcmp($a['league_key'], $b['league_key']) : 0)
            ?: ($a['starts_at'] <=> $b['starts_at']) ?: strcmp($a['id'], $b['id']));

        return ['date' => $date->toDateString(), 'timezone' => $timezone, 'server_time' => now()->timestamp, 'matches' => $matches,
            'feed' => racingFeedHealth('prematch'), 'pinnacle_feed' => $payload['feeds']['prematch'] ?? ['status' => 'waiting']];
    }

    private function selection(array $runner, string $side, array $match): bool
    {
        $name = strtolower(trim((string) ($runner['runner'] ?? '')));

        return match ($side) {
            'home', 'away' => FootballFixtureNames::similarity($name, (string) ($match[$side === 'home' ? 'team1' : 'team2'] ?? '')) >= 80,
            'draw' => in_array($name, ['draw', 'the draw'], true),
            'over', 'under' => $name === $side || str_starts_with($name, $side.' '),
            default => $name === $side,
        };
    }

    /** @return array<string, mixed>|null */
    private function quote(array $runner): ?array
    {
        $current = $runner['currentBackOdds'] ?? $runner['backOdds'] ?? null;
        if (! is_numeric($current) || ! is_finite((float) $current) || (float) $current <= 1) {
            return null;
        }
        $from = (float) ($runner['previousBackOdds'] ?? $current);
        if ($from === (float) $current) {
            foreach (array_reverse($runner['backOddsHistory'] ?? []) as $point) {
                if (is_numeric($point['odds'] ?? null) && (float) $point['odds'] > 1 && (float) $point['odds'] !== (float) $current) {
                    $from = (float) $point['odds'];
                    break;
                }
            }
        }
        $lay = $runner['layOdds'] ?? null;

        return ['current' => (float) $current, 'from' => $from > 1 && is_finite($from) ? $from : (float) $current,
            'lay' => is_numeric($lay) && is_finite((float) $lay) && (float) $lay > 1 ? (float) $lay : null,
            'back_size' => $runner['backSize'] ?? null, 'lay_size' => $runner['laySize'] ?? null];
    }
}
