<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class OddsMonitorDrops
{
    /** @return array{position_key: string, sport: string, pinnacle_event_id: string, market: string, selection: string}|null */
    public static function identity(array $drop): ?array
    {
        if (! in_array($drop['sport'] ?? '', array_column(OddsMonitorMarkets::SPORTS, 2), true) || filter_var($drop['is_live'] ?? false, FILTER_VALIDATE_BOOLEAN) || ($drop['feed'] ?? 'prematch') !== 'prematch' || ! in_array((int) ($drop['period'] ?? 0), [0, 1], true)) {
            return null;
        }
        $sport = (string) $drop['sport'];
        $period = (int) ($drop['period'] ?? 0);
        $event = (string) (($drop['parent_id'] ?? null) ?: ($drop['id'] ?? ''));
        $section = str_replace('_', ' ', strtolower(trim((string) ($drop['sect'] ?? ''))));
        $side = strtolower(trim((string) ($drop['outcome'] ?? '')));
        $line = $drop['point'] ?? $drop['points'] ?? $drop['hdp'] ?? null;
        if (! is_numeric($line) && preg_match('/(?:over|under|total|o\/u)\s*([0-9]+(?:\.[0-9]+)?)/i', $section.' '.$side, $match)) {
            $line = $match[1];
        }
        if (in_array($section, ['moneyline', 'money line', '1x2', 'match odds'], true)) {
            $market = 'match';
            $side = match ($side) {
                '1', 'home' => 'home', 'x', 'draw', 'the draw' => 'draw', '2', 'away' => 'away', default => $side
            };
            if (! in_array($side, ['home', 'draw', 'away'], true)) {
                $name = FootballFixtureNames::team($side);
                $side = $name === FootballFixtureNames::team((string) ($drop['home'] ?? '')) ? 'home'
                    : ($name === FootballFixtureNames::team((string) ($drop['away'] ?? '')) ? 'away' : '');
            }
            $allowed = ['home', 'draw', 'away'];
        } elseif (in_array($section, ['total', 'totals', 'o/u', 'total goals', 'over/under', 'over under', 'total points', 'total games', 'total runs'], true) && is_numeric($line) && (float) $line > 0 && (float) $line <= 1000 && ($sport !== 'soccer' || in_array((float) $line, [0.5, 1.5, 2.5, 3.5, 4.5], true))) {
            $market = rtrim(rtrim(number_format((float) $line, 4, '.', ''), '0'), '.');
            $side = str_starts_with($side, 'over') ? 'over' : (str_starts_with($side, 'under') ? 'under' : '');
            $allowed = ['over', 'under'];
        } elseif (in_array($section, ['both teams to score', 'btts'], true)) {
            $market = 'btts';
            $side = match ($side) {
                'home', '1' => strtolower((string) ($drop['home'] ?? '')), 'away', '2' => strtolower((string) ($drop['away'] ?? '')), default => $side
            };
            $allowed = ['yes', 'no'];
        } else {
            return null;
        }
        if ($event === '' || ! in_array($side, $allowed, true)) {
            return null;
        }

        if ($period === 1) {
            if ($sport !== 'soccer' || ! in_array($market, ['match', '0.5', '1.5'], true)) {
                return null;
            }
            $market = 'first-'.$market;
        }

        return ['position_key' => hash('sha256', ($sport === 'soccer' ? '' : $sport.'|').$event.'|'.$market.'|'.$side), 'sport' => $sport, 'pinnacle_event_id' => $event, 'market' => $market, 'selection' => $side];
    }

    /** Merge repeated drops without replacing the first observed starting price.
     * @param  array<string, array<string, mixed>>  $states
     * @param  list<array<string, mixed>>  $drops
     * @return array<string, array<string, mixed>>
     */
    public function merge(array $states, array $drops): array
    {
        usort($drops, static fn (array $a, array $b): int => ((int) ($a['alerted'] ?? 0) <=> (int) ($b['alerted'] ?? 0)) ?: ((float) ($a['monitor_received_at'] ?? 0) <=> (float) ($b['monitor_received_at'] ?? 0)));
        foreach ($drops as $drop) {
            $identity = self::identity($drop);
            $from = (float) ($drop['from_price'] ?? 0);
            $to = (float) ($drop['to_price'] ?? 0);
            $at = (int) ($drop['alerted'] ?? 0);
            if ($identity === null || ! is_finite($from) || ! is_finite($to) || $to <= 1 || $to >= $from || $at <= 0 || $at > now()->timestamp + 30) {
                continue;
            }
            $key = $identity['position_key'];
            $observed = (int) floor((float) ($drop['monitor_received_at'] ?? $at) * 1000);
            $revision = (string) ($drop['alert_key'] ?? hash('sha256', $key.'|'.$at.'|'.$from.'|'.$to));
            $state = $states[$key] ?? $identity + ['drop_start_odds' => $from, 'drop_start_at' => $at, 'drop_start_observed_at' => $observed, 'initial_odds' => $from, 'initial_at' => $at, 'initial_observed_at' => $observed, 'latest_at' => 0, 'observed_at' => 0, 'drop_id' => ''];
            if ($at < $state['initial_at'] || ($at === (int) $state['initial_at'] && $observed < (float) ($state['initial_observed_at'] ?? $observed))) {
                $state['initial_at'] = $at;
                $state['initial_observed_at'] = $observed;
                $state['initial_odds'] = $from;
            }
            $startOdds = $this->startingOdds($state) ?? $from;
            $state += ['drop_start_odds' => $startOdds, 'drop_start_at' => $state['initial_at'], 'drop_start_observed_at' => $state['initial_observed_at']];
            if (($at < $state['drop_start_at'] || ($at === $state['drop_start_at'] && $observed < $state['drop_start_observed_at']))
                && abs($to - $state['drop_start_odds']) < 0.000001) {
                $state['drop_start_odds'] = $from;
                $state['drop_start_at'] = $at;
                $state['drop_start_observed_at'] = $observed;
            }
            if ($at > $state['latest_at'] || ($at === $state['latest_at'] && $observed >= $state['observed_at'] && $revision !== $state['drop_id'])) {
                if ($state['latest_at'] === 0 || $from > (float) ($state['latest_odds'] ?? 0) + 0.000001) {
                    $state['drop_start_odds'] = $from;
                    $state['drop_start_at'] = $at;
                    $state['drop_start_observed_at'] = $observed;
                }
                $starts = $drop['starts'] ?? $drop['start'] ?? null;
                $starts = is_numeric($starts) ? (int) $starts : (is_string($starts) ? (int) strtotime($starts) : 0);
                if ($starts > 100000000000) {
                    $starts = intdiv($starts, 1000);
                }
                $state = array_replace($state, ['latest_odds' => $to, 'latest_at' => $at, 'observed_at' => $observed, 'drop_id' => $revision,
                    'last_drop_from' => $from, 'payload' => json_encode($drop, JSON_THROW_ON_ERROR), 'starts_at' => $starts, 'expires_at' => $starts + 180]);
            }
            $states[$key] = $state;
        }

        return $states;
    }

    /** Starting price for the current downward run; recover older cached records from their actual last drop.
     * @param  array<string, mixed>  $state
     */
    public function startingOdds(array $state): ?float
    {
        $current = (float) ($state['latest_odds'] ?? 0);
        $payload = json_decode($state['payload'] ?? '{}', true) ?? [];
        $previous = (float) ($state['last_drop_from'] ?? $payload['from_price'] ?? 0);
        if (! is_finite($current) || ! is_finite($previous) || $current <= 1 || $previous <= $current
            || abs((float) ($payload['to_price'] ?? $current) - $current) > 0.000001) {
            return null;
        }
        $start = (float) ($state['drop_start_odds'] ?? $state['initial_odds'] ?? $previous);

        return is_finite($start) && $start > $current ? $start : $previous;
    }

    /** @param list<array<string, mixed>> $drops */
    public function capture(array $drops): void
    {
        usort($drops, static fn (array $a, array $b): int => ((int) ($a['alerted'] ?? 0) <=> (int) ($b['alerted'] ?? 0)) ?: ((float) ($a['monitor_received_at'] ?? 0) <=> (float) ($b['monitor_received_at'] ?? 0)));
        $groups = [];
        $starts = [];
        foreach (OddsMonitorMarkets::SPORTS as [$prefix, $table, $providerSport]) {
            $ids = array_values(array_unique(array_column(array_filter($drops, static fn (array $drop): bool => ($drop['sport'] ?? '') === $providerSport), 'id')));
            $ids = array_values(array_unique(array_merge($ids, array_column(array_filter($drops, static fn (array $drop): bool => ($drop['sport'] ?? '') === $providerSport), 'parent_id'))));
            if ($ids === []) {
                continue;
            }
            foreach (DB::table('pinnacle_betfair_events as mapping')->join($table.'_matches as fixture', 'fixture.betfair_match_id', '=', 'mapping.betfair_event_id')
                ->where('mapping.sport', $providerSport)->whereIn('mapping.pinnacle_event_id', $ids)->pluck('fixture.start_timestamp', 'mapping.pinnacle_event_id') as $id => $start) {
                $starts[$providerSport.'|'.$id] = (int) $start;
            }
        }
        foreach ($drops as $drop) {
            $state = $this->merge([], [$drop]);
            if ($state === []) {
                continue;
            }
            $row = reset($state);
            $scoped = $row['sport'].'|'.$row['pinnacle_event_id'];
            $eventKey = ($row['sport'] === 'soccer' ? '' : $row['sport'].':').$row['pinnacle_event_id'];
            if (isset($starts[$scoped])) {
                $row['starts_at'] = $starts[$scoped];
                $row['expires_at'] = $row['starts_at'] + 180;
            }
            if ($row['starts_at'] <= 0) {
                continue;
            }
            if ($row['expires_at'] <= now()->timestamp) {
                Redis::del('OddsMonitor:event:'.$eventKey);
                Redis::zrem('OddsMonitor:events', $eventKey);

                continue;
            }
            if ($row['starts_at'] > now()->timestamp + 7 * 86400) {
                continue;
            }
            $groups[$eventKey][] = $row;
        }
        foreach ($groups as $event => $rows) {
            Redis::eval(<<<'LUA'
local changed = 0
for _, incoming in ipairs(cjson.decode(ARGV[1])) do
    local encoded = redis.call('HGET', KEYS[1], incoming.position_key)
    local state = encoded and cjson.decode(encoded) or incoming
    local last = cjson.decode(state.payload or '{}')
    local previous = state.last_drop_from or last.from_price or incoming.last_drop_from
    if not state.drop_start_odds then
        state.drop_start_odds = state.initial_odds > state.latest_odds and state.initial_odds or previous
        state.drop_start_at = state.latest_at
        state.drop_start_observed_at = state.observed_at
    end
    if (incoming.latest_at < state.drop_start_at or (incoming.latest_at == state.drop_start_at and incoming.observed_at < state.drop_start_observed_at)) and math.abs(incoming.latest_odds - state.drop_start_odds) < 0.000001 then
        state.drop_start_odds = incoming.last_drop_from
        state.drop_start_at = incoming.latest_at
        state.drop_start_observed_at = incoming.observed_at
        changed = changed + 1
    end
    if incoming.initial_at < state.initial_at or (incoming.initial_at == state.initial_at and incoming.initial_observed_at < (state.initial_observed_at or incoming.initial_observed_at)) then
        state.initial_at = incoming.initial_at
        state.initial_observed_at = incoming.initial_observed_at
        state.initial_odds = incoming.initial_odds
        changed = changed + 1
    end
    if not encoded or incoming.latest_at > state.latest_at or (incoming.latest_at == state.latest_at and incoming.observed_at >= state.observed_at and incoming.drop_id ~= state.drop_id) then
        if not encoded or incoming.last_drop_from > state.latest_odds + 0.000001 then
            state.drop_start_odds = incoming.last_drop_from
            state.drop_start_at = incoming.latest_at
            state.drop_start_observed_at = incoming.observed_at
        end
        for _, field in ipairs({'last_drop_from','latest_odds','latest_at','observed_at','drop_id','payload','expires_at','starts_at'}) do state[field] = incoming[field] end
        changed = changed + 1
    end
    state.expires_at = incoming.expires_at
    state.starts_at = incoming.starts_at
    redis.call('HSET', KEYS[1], incoming.position_key, cjson.encode(state))
end
redis.call('EXPIREAT', KEYS[1], ARGV[2])
redis.call('ZADD', KEYS[2], ARGV[2], ARGV[3])
redis.call('ZREMRANGEBYSCORE', KEYS[2], '-inf', ARGV[4])
redis.call('EXPIRE', KEYS[2], 604980)
if changed > 0 then redis.call('INCR', KEYS[3]); redis.call('EXPIRE', KEYS[3], 604980) end
return changed
LUA, 3, 'OddsMonitor:event:'.$event, 'OddsMonitor:events', 'OddsMonitor:revision', json_encode($rows, JSON_THROW_ON_ERROR), max(array_column($rows, 'expires_at')), (string) $event, now()->timestamp);
        }
    }

    /** @return array<string, array<string, mixed>> */
    public function positions(int $start, int $end, string $sport = 'football'): array
    {
        $positions = [];
        $providerSport = OddsMonitorMarkets::SPORTS[$sport][2];
        foreach (Redis::zrangebyscore('OddsMonitor:events', max(now()->timestamp, $start + 180), $end + 180) as $event) {
            $eventSport = str_contains((string) $event, ':') ? explode(':', (string) $event, 2)[0] : 'soccer';
            if ($eventSport !== $providerSport) {
                continue;
            }
            foreach (Redis::hgetall('OddsMonitor:event:'.$event) as $key => $value) {
                $state = json_decode($value, true);
                if (is_array($state) && ($state['sport'] ?? 'soccer') === OddsMonitorMarkets::SPORTS[$sport][2] && ($state['expires_at'] ?? 0) > now()->timestamp) {
                    $positions[$key] = $state;
                }
            }
        }

        return $positions;
    }
}
