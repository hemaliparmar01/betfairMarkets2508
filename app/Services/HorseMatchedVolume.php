<?php

namespace App\Services;

class HorseMatchedVolume
{
    /** Bounded synchronized market snapshots; never substitute offered sizes for matched trades. */
    public static function observe(array $runners, array $previous, int $start, float $observedAt, float $now, array $feed): array
    {
        $book = BetfairMatchedVolume::book($runners);
        if ($book['total'] === null || $now < $start - 600 || $now >= $start || $observedAt > $now + 5 || $now - $observedAt > 90
            || ($feed['state'] ?? '') !== 'live' || empty($feed['session']) || $now - ($feed['last_frame_at'] ?? 0) > 90) {
            return [];
        }
        foreach ($runners as $runner) {
            if (! BetfairFeedSession::matches($runner['liquidity_session'] ?? null, $feed['session'])) {
                return [];
            }
        }
        $members = array_keys($book['amounts']);
        sort($members);
        $identity = hash('sha256', json_encode([$start, $members]));
        $points = ($previous['identity'] ?? '') === $identity && BetfairFeedSession::matches($previous['session'] ?? null, $feed['session']) ? ($previous['points'] ?? []) : [];
        $last = $points === [] ? null : $points[array_key_last($points)];
        if ($last !== null && $observedAt <= $last['at']) {
            return $previous;
        }
        if ($last !== null) {
            foreach ($book['amounts'] as $id => $amount) {
                if ($observedAt - $last['at'] > 90 || $amount < ($last['amounts'][$id] ?? INF)) {
                    $points = [];
                    break;
                }
            }
        }
        if ($points !== [] && $observedAt - $points[array_key_last($points)]['at'] < 10) {
            return $previous;
        }
        $odds = [];
        foreach ($runners as $runner) {
            $price = BetfairMatchedVolume::amount($runner['currentBackOdds'] ?? $runner['backOdds'] ?? null);
            $odds[BetfairMatchedVolume::identity($runner)] = $price > 1 ? $price : null;
        }
        $points = array_values(array_filter($points, static fn (array $point): bool => $point['at'] >= $observedAt - 365));
        $points[] = ['at' => $observedAt, 'amounts' => $book['amounts'], 'odds' => $odds];

        return ['identity' => $identity, 'session' => $feed['session'], 'points' => array_slice($points, -38)];
    }

    /** Full-window deltas use one common timestamp for every runner and the race total. */
    public static function summaries(array $runners, array $state, float $now, ?array $feed = null): array
    {
        $book = BetfairMatchedVolume::book($runners);
        $points = $state['points'] ?? [];
        if ($feed !== null && (($feed['state'] ?? '') !== 'live' || ! BetfairFeedSession::matches($feed['session'] ?? null, $state['session'] ?? null) || $now - ($feed['last_frame_at'] ?? 0) > 90)) {
            $points = [];
        }
        $last = $points === [] ? null : $points[array_key_last($points)];
        if ($last !== null) {
            $members = array_keys($book['amounts']);
            $previousMembers = array_keys($last['amounts']);
            sort($members);
            sort($previousMembers);
            if ($book['total'] === null || $members !== $previousMembers) {
                $last = null;
                $points = [];
            } else {
                foreach ($book['amounts'] as $id => $amount) {
                    if ($amount < $last['amounts'][$id]) {
                        $last = null;
                        $points = [];
                        break;
                    }
                }
            }
        }
        $anchor = null;
        if ($last !== null && $now - $last['at'] <= 90) {
            foreach ($points as $point) {
                if ($point['at'] <= $last['at'] - 300) {
                    $anchor = $point;
                }
            }
        }
        $deltas = [];
        if ($anchor !== null) {
            foreach ($last['amounts'] as $id => $amount) {
                $deltas[$id] = max(0, $amount - $anchor['amounts'][$id]);
            }
        }
        $inflow = $anchor === null ? null : array_sum($deltas);
        $summaries = [];
        foreach ($runners as $runner) {
            $id = BetfairMatchedVolume::identity($runner);
            $share = $inflow > 0 ? 100 * ($deltas[$id] ?? 0) / $inflow : null;
            $before = $anchor['odds'][$id] ?? null;
            $after = $last['odds'][$id] ?? null;
            $direction = ($deltas[$id] ?? 0) > 0 && $before > 1 && $after > 1 ? ($after < $before ? 'back' : ($after > $before ? 'lay' : 'neutral')) : 'neutral';
            $summaries[$id] = ['currency' => 'GBP', 'update_interval_seconds' => 60, 'matched' => BetfairMatchedVolume::amount($runner['matched'] ?? null), 'market_total' => $book['total'], 'share_pct' => $book['shares'][$id] ?? null,
                'new_5m' => $deltas[$id] ?? null, 'race_new_5m' => $inflow, 'inflow_share_pct' => $share, 'direction' => $direction,
                'score' => ($share ?? 0) * ($direction === 'back' ? 1 : ($direction === 'lay' ? -1 : 0)),
                'window_seconds' => $anchor === null ? null : $last['at'] - $anchor['at'], 'observed_at' => $last['at'] ?? null,
                'trend' => array_map(static fn (array $point): float => (float) ($point['amounts'][$id] ?? 0), $points)];
        }

        return $summaries;
    }
}
