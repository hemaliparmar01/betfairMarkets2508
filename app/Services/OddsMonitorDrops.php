<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;

class OddsMonitorDrops
{
    /** @return array{position_key: string, pinnacle_event_id: string, market: string, selection: string}|null */
    public static function identity(array $drop): ?array
    {
        if (($drop['sport'] ?? '') !== 'soccer' || ($drop['is_live'] ?? false) || ($drop['feed'] ?? 'prematch') !== 'prematch' || (int) ($drop['period'] ?? 0) !== 0) {
            return null;
        }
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
        } elseif (in_array($section, ['total', 'totals', 'o/u', 'total goals', 'over/under', 'over under'], true) && is_numeric($line) && in_array((float) $line, [0.5, 1.5, 2.5, 3.5, 4.5], true)) {
            $market = number_format((float) $line, 1, '.', '');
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

        return ['position_key' => hash('sha256', $event.'|'.$market.'|'.$side), 'pinnacle_event_id' => $event, 'market' => $market, 'selection' => $side];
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
            $state = $states[$key] ?? $identity + ['initial_odds' => $from, 'initial_at' => $at, 'initial_observed_at' => $observed, 'latest_at' => 0, 'observed_at' => 0, 'drop_id' => ''];
            if ($at < $state['initial_at'] || ($at === (int) $state['initial_at'] && $observed < (float) ($state['initial_observed_at'] ?? $observed))) {
                $state['initial_at'] = $at;
                $state['initial_observed_at'] = $observed;
                $state['initial_odds'] = $from;
            }
            if ($at > $state['latest_at'] || ($at === $state['latest_at'] && $observed >= $state['observed_at'] && $revision !== $state['drop_id'])) {
                $starts = $drop['starts'] ?? $drop['start'] ?? null;
                $starts = is_numeric($starts) ? (int) $starts : (is_string($starts) ? (int) strtotime($starts) : 0);
                if ($starts > 100000000000) {
                    $starts = intdiv($starts, 1000);
                }
                $state = array_replace($state, ['latest_odds' => $to, 'latest_at' => $at, 'observed_at' => $observed, 'drop_id' => $revision,
                    'payload' => json_encode($drop, JSON_THROW_ON_ERROR), 'starts_at' => $starts, 'expires_at' => $starts + 180]);
            }
            $states[$key] = $state;
        }

        return $states;
    }

    /** @param list<array<string, mixed>> $drops */
    public function capture(array $drops): void
    {
        $groups = [];
        $eventIds = array_values(array_unique(array_filter(array_map(static fn (array $drop): ?string => self::identity($drop)['pinnacle_event_id'] ?? null, $drops))));
        $starts = DB::table('pinnacle_betfair_events as mapping')
            ->join('football_matches as fixture', 'fixture.betfair_match_id', '=', 'mapping.betfair_event_id')
            ->where('mapping.sport', 'soccer')->whereIn('mapping.pinnacle_event_id', $eventIds)
            ->pluck('fixture.start_timestamp', 'mapping.pinnacle_event_id');
        foreach ($drops as $drop) {
            $state = $this->merge([], [$drop]);
            if ($state === []) {
                continue;
            }
            $row = reset($state);
            if (isset($starts[$row['pinnacle_event_id']])) {
                $row['starts_at'] = (int) $starts[$row['pinnacle_event_id']];
                $row['expires_at'] = $row['starts_at'] + 180;
            }
            if ($row['starts_at'] <= 0) {
                continue;
            }
            if ($row['expires_at'] <= now()->timestamp) {
                Redis::del('OddsMonitor:event:'.$row['pinnacle_event_id']);
                Redis::zrem('OddsMonitor:events', $row['pinnacle_event_id']);

                continue;
            }
            if ($row['starts_at'] > now()->timestamp + 7 * 86400) {
                continue;
            }
            $groups[$row['pinnacle_event_id']][] = $row;
        }
        foreach ($groups as $event => $rows) {
            Redis::eval(<<<'LUA'
local changed = 0
for _, incoming in ipairs(cjson.decode(ARGV[1])) do
    local encoded = redis.call('HGET', KEYS[1], incoming.position_key)
    local state = encoded and cjson.decode(encoded) or incoming
    if incoming.initial_at < state.initial_at or (incoming.initial_at == state.initial_at and incoming.initial_observed_at < (state.initial_observed_at or incoming.initial_observed_at)) then
        state.initial_at = incoming.initial_at
        state.initial_observed_at = incoming.initial_observed_at
        state.initial_odds = incoming.initial_odds
        changed = changed + 1
    end
    if not encoded or incoming.latest_at > state.latest_at or (incoming.latest_at == state.latest_at and incoming.observed_at >= state.observed_at and incoming.drop_id ~= state.drop_id) then
        for _, field in ipairs({'latest_odds','latest_at','observed_at','drop_id','payload','expires_at','starts_at'}) do state[field] = incoming[field] end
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
    public function positions(int $start, int $end): array
    {
        $positions = [];
        foreach (Redis::zrangebyscore('OddsMonitor:events', max(now()->timestamp, $start + 180), $end + 180) as $event) {
            foreach (Redis::hgetall('OddsMonitor:event:'.$event) as $key => $value) {
                $state = json_decode($value, true);
                if (is_array($state) && ($state['expires_at'] ?? 0) > now()->timestamp) {
                    $positions[$key] = $state;
                }
            }
        }

        return $positions;
    }
}
