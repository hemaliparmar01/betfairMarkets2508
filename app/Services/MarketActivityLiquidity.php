<?php

namespace App\Services;

class MarketActivityLiquidity
{
    /** @return array{minimum_size: float, minimum_size_ratio: float} */
    public static function limits(): array
    {
        return [
            'minimum_size' => (float) config('services.market_activity_liquidity.minimum_size', 25),
            'minimum_size_ratio' => (float) config('services.market_activity_liquidity.minimum_size_ratio', 5),
        ];
    }

    /** @param array<string, mixed> $event */
    public static function visible(array $event, ?float $now = null): bool
    {
        $now ??= microtime(true);
        if (($event['stale'] ?? true) || ($event['removed'] ?? false) || ($event['streamRemoved'] ?? false)
            || ($event['active'] ?? true) === false || ($event['liquidityValid'] ?? true) === false
            || ! is_numeric($event['freshUntil'] ?? null) || (float) $event['freshUntil'] <= $now) {
            return false;
        }
        $favorite = self::book($event['runners'] ?? []);
        if ($favorite === null) {
            return false;
        }
        $limits = self::limits();
        $minimum = min($favorite['backSize'], $favorite['laySize']);

        return $minimum >= $limits['minimum_size']
            && max($favorite['backSize'], $favorite['laySize']) / $minimum > $limits['minimum_size_ratio'];
    }

    /** @param list<array<string, mixed>> $runners
     * @return array<string, mixed>|null
     */
    private static function book(array $runners): ?array
    {
        if ($runners === []) {
            return null;
        }
        $favorite = null;
        foreach ($runners as $runner) {
            foreach (['back', 'lay', 'backSize', 'laySize'] as $field) {
                if (! is_numeric($runner[$field] ?? null) || ! is_finite((float) $runner[$field])) {
                    return null;
                }
            }
            if ($runner['back'] <= 1 || $runner['lay'] <= 1 || $runner['lay'] < $runner['back']
                || $runner['backSize'] <= 0 || $runner['laySize'] <= 0) {
                return null;
            }
            if ($favorite === null || $runner['back'] < $favorite['back']) {
                $favorite = $runner;
            }
        }

        return $favorite;
    }

    /**
     * Compact quote evidence for filtering the existing fixture index before pagination.
     * No histories, payload copies or new Redis keys are retained.
     *
     * @param  array<string, mixed>  $match
     * @return array<string, array<string, mixed>>
     */
    public static function summaries(array $match): array
    {
        $summaries = [];
        foreach ($match['markets'] ?? [] as $key => $runners) {
            $book = self::book(array_values(array_map(static fn (array $runner): array => [
                'back' => (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0),
                'lay' => (float) ($runner['layOdds'] ?? 0),
                'backSize' => (float) ($runner['backSize'] ?? 0), 'laySize' => (float) ($runner['laySize'] ?? 0),
            ], $runners)));
            if ($book === null) {
                continue;
            }
            $open = ! in_array($match['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true);
            $sources = [];
            foreach ($runners as $runner) {
                $open = $open && ! in_array($runner['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true);
                $source = ['liquidity_updated_at' => (float) ($runner['liquidity_updated_at'] ?? 0)];
                if (! empty($runner['liquidity_session'])) {
                    $source['liquidity_session'] = (float) $runner['liquidity_session'];
                    $source['liquidity_feed'] = $runner['liquidity_feed'] ?? (($match['result_status'] ?? '') === 'Live' ? 'live' : 'prematch');
                }
                $identity = json_encode([$source['liquidity_session'] ?? null, $source['liquidity_feed'] ?? null], JSON_THROW_ON_ERROR);
                if (! isset($sources[$identity]) || $source['liquidity_updated_at'] < $sources[$identity]['liquidity_updated_at']) {
                    $sources[$identity] = $source;
                }
            }
            $summaries[(string) $key] = ['book' => $book, 'open' => $open, 'sources' => array_values($sources),
                'market_type' => $runners[array_key_first($runners)]['marketType'] ?? null,
                'prematch_drop' => array_any($runners, static fn (array $runner): bool => hasMeaningfulOpeningOdds($runner) && ($runner['prematch_drop_triggered'] ?? false) === true),
                'shock_at' => max([0, ...array_map(static fn (array $runner): int => hasMeaningfulOpeningOdds($runner) ? (int) ($runner['market_shock_detected_at'] ?? 0) : 0, array_values($runners))]),
            ];
        }

        return $summaries;
    }

    /**
     * Select healthy market rows before pagination, without reading rejected record payloads.
     *
     * @param  list<array<string, mixed>>  $matches
     * @return array{matches: list<array<string, mixed>>, has_more: bool, next_page: ?int}
     */
    public static function paginateMatches(array $matches, int $page, int $perPage, bool $racing = false): array
    {
        self::rememberWaitingFixtures($matches);
        $health = [];
        $now = microtime(true);
        $filter = request()->input('type');
        $market = request()->input('market_name');
        $offset = ($page - 1) * $perPage;
        $total = 0;
        $selected = [];
        foreach ($matches as $match) {
            $books = $match['_market_activity_books'] ?? self::summaries($match);
            $types = $match['_market_activity'][0] ?? prepareMatchOddsMonitoring($match, marketActivitySummary: true)[0];
            $keys = [];
            foreach ($types as $key => $type) {
                if (($racing && $type !== 'WIN') || ($market !== null && $market !== '' && $market !== 'active' && $market !== $type)) {
                    continue;
                }
                $book = $books[$key] ?? null;
                if ($book !== null) {
                    if (! self::visibleSummary($book, $health, $now)
                        || ($filter === 'prematch_drops' && array_key_exists('prematch_drop', $book) && ! $book['prematch_drop'])
                        || ($filter === 'market_shock' && array_key_exists('shock_at', $book) && $book['shock_at'] < $now - 1200)) {
                        continue;
                    }
                } elseif (array_key_exists('_market_activity_books', $match) || ! empty($match['markets'])) {
                    continue;
                }
                if ($total >= $offset && $total < $offset + $perPage) {
                    $keys[] = $key;
                }
                $total++;
            }
            if ($keys !== []) {
                $match['_market_activity_keys'] = array_fill_keys($keys, true);
                $selected[] = $match;
            }
        }

        return ['matches' => $selected, 'has_more' => $total > $offset + $perPage, 'next_page' => $total > $offset + $perPage ? $page + 1 : null];
    }

    /**
     * Keep fixture identities available during feed recovery, without exposing old quotes as signals.
     * Call only after the sport, permissions, favorites and time-window filters have run.
     *
     * @param  array<string|int, array<string, mixed>>  $matches
     */
    public static function rememberWaitingFixtures(array $matches): void
    {
        $fixtures = [];
        foreach ($matches as $key => $match) {
            if (($match['result_status'] ?? '') !== 'Prematch'
                || ! MarketActivityTiming::matchesStartWindow((int) ($match['timestamp'] ?? 0))
                || ! empty($match['internal_backup']) || ! empty($match['hidden'])) {
                continue;
            }
            $name = trim(implode(' — ', array_filter([$match['team1'] ?? '', $match['team2'] ?? ''])));
            if ($name === '') {
                continue;
            }
            $identity = (string) ($match['unique_key'] ?? $key);
            $fixtures[$identity] = ['id' => $identity, 'name' => $name,
                'competition' => (string) ($match['tournament'] ?? ''), 'timestamp' => (int) $match['timestamp']];
        }
        uasort($fixtures, static fn (array $left, array $right): int => ($left['timestamp'] <=> $right['timestamp']) ?: strcmp($left['id'], $right['id']));
        request()->attributes->set('market_activity_waiting_fixtures', array_slice(array_values($fixtures), 0, 20));
    }

    /**
     * @param  array<string, array<string, mixed>>  $records
     * @param  list<array<string, mixed>>  $selected
     * @return array<string, array<string, mixed>>
     */
    public static function selectedRecords(array $records, array $selected): array
    {
        $result = [];
        $health = [];
        foreach ($selected as $entry) {
            $key = $entry['unique_key'];
            if (! isset($records[$key])) {
                continue;
            }
            $match = $records[$key];
            $match['markets'] = array_intersect_key($match['markets'] ?? [], $entry['_market_activity_keys'] ?? []);
            $books = self::summaries($match);
            foreach (array_keys($match['markets']) as $marketKey) {
                if (! isset($books[$marketKey]) || ! self::visibleSummary($books[$marketKey], $health)) {
                    unset($match['markets'][$marketKey]);
                }
            }
            if ($match['markets'] !== []) {
                $result[$key] = $match;
            }
        }

        return $result;
    }

    /**
     * @param  list<array<string, mixed>>  $incoming
     * @param  array<string|int, array<string, mixed>>  $previous
     * @param  array<string, array<string, mixed>>  $health
     * @return array<string, mixed>
     */
    public static function continuity(array $incoming, array $previous, string $feed, array &$health): array
    {
        if ($previous === [] || ! array_any($previous, static fn (array $runner): bool => ! empty($runner['liquidity_session']))) {
            return [];
        }
        $identity = static fn (array $runner): string => json_encode([(string) ($runner['runnerId'] ?? $runner['runner'] ?? ''), (float) ($runner['handicap'] ?? 0)], JSON_THROW_ON_ERROR);
        $old = array_map($identity, array_values($previous));
        $new = array_map($identity, array_values($incoming));
        sort($old, SORT_STRING);
        sort($new, SORT_STRING);

        return ($health[$feed] ??= racingFeedHealth($feed)) + ['feed' => $feed, 'same_members' => $old === $new];
    }

    /** @param array<string, mixed> $runner
     * @param  array<string, array<string, mixed>>  $feedHealth
     * @return array{stale: bool, expires_at: float}
     */
    public static function freshness(array $runner, float $now, array &$feedHealth, string $defaultFeed = 'prematch'): array
    {
        $updated = (float) ($runner['liquidity_updated_at'] ?? 0);
        if (! empty($runner['liquidity_session'])) {
            $feed = $runner['liquidity_feed'] ?? $defaultFeed;
            $health = $feedHealth[$feed] ??= racingFeedHealth($feed);

            return ['stale' => $updated <= 0 || $health['state'] !== 'live'
                || ! BetfairFeedSession::matches($runner['liquidity_session'], $health['session'] ?? null),
                'expires_at' => (float) ($health['checked_at'] ?? 0) + 75];
        }

        return ['stale' => $updated <= 0 || $now - $updated > 75, 'expires_at' => $updated + 75];
    }

    /** @param array<string, mixed> $summary
     * @param  array<string, array<string, mixed>>  $feedHealth
     */
    public static function visibleSummary(array $summary, array &$feedHealth, ?float $now = null): bool
    {
        $now ??= microtime(true);
        if (empty($summary['sources']) || ! is_array($summary['book'] ?? null) || ! is_bool($summary['open'] ?? null)) {
            return false;
        }
        $expires = PHP_FLOAT_MAX;
        foreach ($summary['sources'] ?? [] as $source) {
            $freshness = self::freshness($source, $now, $feedHealth);
            if ($freshness['stale']) {
                return false;
            }
            $expires = min($expires, $freshness['expires_at']);
        }

        return self::visible(['runners' => [$summary['book']], 'stale' => false,
            'active' => $summary['open'], 'freshUntil' => $expires], $now);
    }
}
