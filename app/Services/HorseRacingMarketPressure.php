<?php

namespace App\Services;

class HorseRacingMarketPressure
{
    /**
     * Consume only fresh WebSocket observations. Totals use constant space per runner.
     * Only price-corroborated reductions count toward directional activity.
     * Quiet delta books retain their comparison state while the same feed session is live.
     * observed_at is the last real quote; validated_at is the latest feed-health validation.
     * Final-five changes are assigned by the incoming observation time, not an inferred trade time.
     * Before monitoring, retain only the last book as a baseline; do not accumulate activity.
     * Cancellations and best-price changes remain indistinguishable from consumption.
     *
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $race
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public static function observe(array $quote, array $state, array $race, float $now, array $feed): array
    {
        $start = (int) ($race['timestamp'] ?? 0);
        if ($start <= 0) {
            return [];
        }
        if ($now >= $start) {
            return $state;
        }
        if (empty($quote['liquidity_session'])) {
            return $state;
        }
        if (($feed['state'] ?? '') !== 'live' || in_array($race['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)
            || ($race['result_status'] ?? '') === 'Finished') {
            return [];
        }
        $updates = $quote['_odds_updates'] ?? [$quote + ['observed_at' => $quote['_observed_at'] ?? $now]];
        foreach ($updates as $update) {
            $point = array_replace($quote, $update);
            $at = (float) ($point['observed_at'] ?? $now);
            if ($at >= $start || $at > $now || $now - $at > 75
                || ! BetfairFeedSession::matches($point['liquidity_session'] ?? null, $feed['session'] ?? null)
                || ($point['liquidity_feed'] ?? '') !== 'horse_prematch') {
                continue;
            }
            if (! self::valid($point) || in_array($point['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)) {
                $state = [];

                continue;
            }
            if ($at <= (float) ($state['at'] ?? 0)) {
                continue;
            }
            $identity = hash('xxh3', json_encode([2, $start, (string) ($quote['marketId'] ?? ''), (string) ($quote['runnerId'] ?? ''),
                (float) ($quote['handicap'] ?? 0), (float) $point['liquidity_session'], $point['liquidity_book'] ?? null], JSON_THROW_ON_ERROR));
            $book = array_map('floatval', array_intersect_key($point, array_flip(['backOdds', 'layOdds', 'backSize', 'laySize'])));
            if (($state['identity'] ?? '') !== $identity || $at < $start - 600) {
                $state = ['identity' => $identity, 'start' => $start, 'session' => (float) $point['liquidity_session'], 'at' => $at, 'book' => $book,
                    'total' => self::emptyTotals($book['backOdds'], $book['layOdds']), 'final_five' => self::emptyTotals($book['backOdds'], $book['layOdds'])];

                continue;
            }
            $backRemoved = max(0, $state['book']['backSize'] - $book['backSize']);
            $layRemoved = max(0, $state['book']['laySize'] - $book['laySize']);
            $backMove = $book['backOdds'] <=> $state['book']['backOdds'];
            $layMove = $book['layOdds'] <=> $state['book']['layOdds'];
            $changes = [
                'back_activity' => $backMove < 0 ? $backRemoved : 0.0,
                'lay_activity' => $layMove > 0 ? $layRemoved : 0.0,
                'conflicts' => ($backRemoved > 0 && $backMove > 0) || ($layRemoved > 0 && $layMove < 0) ? 1.0 : 0.0,
                'back_added' => max(0, $book['backSize'] - $state['book']['backSize']),
                'lay_added' => max(0, $book['laySize'] - $state['book']['laySize']),
            ];
            foreach (['total', 'final_five'] as $window) {
                if ($window === 'final_five' && $at < $start - 300) {
                    $state[$window] = self::emptyTotals($book['backOdds'], $book['layOdds']);

                    continue;
                }
                if ($window === 'final_five' && $state['at'] < $start - 300) {
                    $state[$window] = self::emptyTotals($state['book']['backOdds'], $state['book']['layOdds']);
                }
                foreach ($changes as $field => $value) {
                    $state[$window][$field] += $value;
                    if (! is_finite($state[$window][$field])) {
                        return [];
                    }
                }
                $state[$window]['observations']++;
                $state[$window]['last_odds'] = $book['backOdds'];
                if ($backMove !== 0 || $layMove !== 0 || $changes['conflicts'] > 0) {
                    $state[$window]['last_conflict'] = $changes['conflicts'] > 0;
                }
            }
            $state['book'] = $book;
            $state['at'] = $at;
        }

        return $state;
    }

    /** @param array<string, mixed> $point */
    private static function valid(array $point): bool
    {
        foreach (['backOdds', 'layOdds', 'backSize', 'laySize'] as $field) {
            if (! is_numeric($point[$field] ?? null) || ! is_finite((float) $point[$field])) {
                return false;
            }
        }

        return $point['backOdds'] > 1 && $point['layOdds'] >= $point['backOdds'] && $point['backSize'] >= 0 && $point['laySize'] >= 0;
    }

    /** @return array<string, int|float|bool> */
    private static function emptyTotals(float $odds, float $layOdds): array
    {
        return ['back_activity' => 0.0, 'lay_activity' => 0.0, 'back_added' => 0.0, 'lay_added' => 0.0,
            'first_odds' => $odds, 'first_lay_odds' => $layOdds, 'last_odds' => $odds, 'conflicts' => 0.0, 'last_conflict' => false, 'observations' => 0];
    }

    /**
     * @param  array<string, mixed>  $state
     * @param  array<string, mixed>  $race
     * @param  array<string, mixed>  $feed
     * @return array<string, mixed>
     */
    public static function summary(array $state, array $race, float $now, array $feed): array
    {
        $start = (int) ($race['timestamp'] ?? 0);
        $stopped = $start > 0 && $now >= $start;
        $status = $start <= 0 || $now < $start - 600 ? 'waiting' : ($stopped ? 'stopped' : 'collecting');
        $known = ($state['start'] ?? null) === $start && isset($state['total'], $state['final_five']);
        $healthy = ($feed['state'] ?? '') === 'live' && BetfairFeedSession::matches($feed['session'] ?? null, $state['session'] ?? null)
            && ($race['result_status'] ?? '') !== 'Finished'
            && ! in_array($race['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true);
        if ($status !== 'waiting' && ! $stopped && $known) {
            $status = $healthy ? (($state['total']['observations'] ?? 0) > 0 ? 'monitoring' : 'collecting') : 'stale';
        }
        $available = $known && $status !== 'waiting' && ($stopped || $healthy);

        return ['status' => $status, 'monitoring' => ! $stopped && in_array($status, ['monitoring', 'collecting'], true),
            'final_five' => $start > 0 && $now >= $start - 300, 'starts_at' => $start - 600, 'stops_at' => $start,
            'observed_at' => $known ? $state['at'] : null, 'validated_at' => $healthy ? $now : null,
            'baseline_back_odds' => $known ? $state['total']['first_odds'] : null,
            'baseline_lay_odds' => $known ? ($state['total']['first_lay_odds'] ?? null) : null,
            'total' => self::metrics($available ? $state['total'] : []),
            'last_five' => self::metrics($available ? $state['final_five'] : [])];
    }

    /** @param array<string, mixed> $totals
     * @return array<string, mixed>
     */
    private static function metrics(array $totals): array
    {
        $available = ($totals['observations'] ?? 0) > 0;
        $back = $available ? (float) $totals['back_activity'] : null;
        $lay = $available ? (float) $totals['lay_activity'] : null;
        $sum = ($back ?? 0) + ($lay ?? 0);
        $net = $available && $sum > 0 ? ($back - $lay) / $sum * 100 : null;
        $odds = ! $available ? null : ($totals['last_odds'] <=> $totals['first_odds']);
        $mixed = $available && (($totals['last_conflict'] ?? (($totals['conflicts'] ?? 0) > 0))
            || ($net !== null && (($net > 0 && $odds > 0) || ($net < 0 && $odds < 0))));

        return ['available' => $available, 'back_activity' => $back, 'lay_activity' => $lay,
            'back_added' => $available ? (float) $totals['back_added'] : null,
            'lay_added' => $available ? (float) $totals['lay_added'] : null,
            'back_percent' => $net === null || $mixed ? null : $back / $sum * 100,
            'lay_percent' => $net === null || $mixed ? null : $lay / $sum * 100,
            'net' => $mixed ? null : $net, 'mixed' => $mixed,
            'odds_direction' => $odds === null ? null : ($odds < 0 ? 'shortening' : ($odds > 0 ? 'drifting' : 'unchanged')),
            'direction' => $net === null || $net === 0.0 || $mixed ? 'NEUTRAL' : ($net > 0 ? 'BACK' : 'LAY')];
    }
}
