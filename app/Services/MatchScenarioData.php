<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MatchScenarioData
{
    public const MARKETS = ['match', '0.5', '1.5', '2.5', '3.5', '4.5', 'btts'];

    public function build(string $sport, object $fixture): array
    {
        [$prefix, $table, $providerSport] = OddsMonitorMarkets::SPORTS[$sport];
        $match = json_decode($fixture->payload ?? '{}', true) ?? [];
        $match = array_replace($match, ['team1' => $fixture->team1, 'team2' => $fixture->team2, 'tournament' => $fixture->tournament,
            'timestamp' => (int) $fixture->start_timestamp]);
        $cache = sportsMatchRecordCache($prefix.':matches');
        $cached = $cache?->read(matchKeys: [$fixture->unique_key])[$fixture->unique_key] ?? null;
        if (is_array($cached)) {
            $match = array_replace($match, $cached);
        }
        $runners = array_merge([], ...array_values($match['markets'] ?? []));
        $books = [];
        foreach ($runners as $runner) {
            $books[(string) ($runner['marketId'] ?? '')][] = $runner;
        }
        $databaseBooks = [];
        foreach (DB::table($table.'_markets')->where($table.'_match_unique_key', $fixture->unique_key)->pluck('payload') as $json) {
            $runner = json_decode($json, true);
            if (is_array($runner) && isset($runner['marketId'])) {
                $databaseBooks[(string) $runner['marketId']][] = $runner;
            }
        }
        foreach ($databaseBooks as $id => $databaseBook) {
            $cachedBook = $books[$id] ?? [];
            if ($cachedBook === []) {
                $books[$id] = $databaseBook;

                continue;
            }
            if (array_any($cachedBook, static fn (array $runner): bool => ! empty($runner['suspended'])
                || in_array($runner['market_status'] ?? 'OPEN', ['CLOSED', 'SUSPENDED'], true))) {
                continue;
            }
            if (count($cachedBook) < count($databaseBook)) {
                $books[$id] = $databaseBook;
            }
        }
        $runners = array_merge([], ...array_values($books));
        $data = ['sport' => $sport, 'event_id' => (string) $fixture->betfair_match_id, 'match' => $fixture->team1.' — '.$fixture->team2,
            'home' => $fixture->team1, 'away' => $fixture->team2, 'league' => $fixture->tournament,
            'country' => $match['tournament_country'] ?? $match['country'] ?? '', 'kickoff' => (int) $fixture->start_timestamp,
            'observed_at' => now()->timestamp, 'currency' => 'GBP', 'matched_total' => null, 'markets' => [], 'data_gaps' => []];
        $pinnacle = $this->pinnacle($providerSport, (string) $fixture->betfair_match_id, (int) $fixture->start_timestamp);
        foreach (self::MARKETS as $market) {
            $groups = [];
            foreach ($runners as $runner) {
                if (OddsMonitorMarkets::matches($runner, $market, $sport) && ($runner['market_status'] ?? 'OPEN') === 'OPEN') {
                    $groups[(string) $runner['marketId']][] = $runner;
                }
            }
            $sides = OddsMonitorMarkets::sides($market, $sport);
            $selected = [];
            foreach ($groups as $book) {
                $candidate = [];
                foreach ($book as $runner) {
                    $side = $this->side((string) ($runner['runner'] ?? ''), $market, $match);
                    if ($side !== null && in_array($side, $sides, true)) {
                        if (isset($candidate[$side])) {
                            $candidate = [];
                            break;
                        }
                        $candidate[$side] = $runner;
                    }
                }
                if (count($candidate) === count($sides)) {
                    $selected[] = $candidate;
                }
            }
            if (count($selected) !== 1) {
                $data['data_gaps'][] = $market.': missing or ambiguous Betfair market';

                continue;
            }
            $book = $selected[0];
            $volume = BetfairMatchedVolume::book(array_values($book));
            if ($market === 'match') {
                $data['matched_total'] = $volume['total'];
            }
            foreach ($book as $side => $runner) {
                $opening = $runner['monitor_matched_baseline']['odds'] ?? null;
                if (! OddsMonitorBaseline::valid($runner['monitor_matched_baseline'] ?? null)) {
                    $opening = null;
                }
                $bf = $this->odds($opening, $runner['currentBackOdds'] ?? $runner['backOdds'] ?? null, $runner['backOddsHistory'] ?? []);
                $health = [];
                $freshness = MarketActivityLiquidity::freshness($runner, microtime(true), $health);
                $bf['stale'] = $freshness['stale'];
                $bf['history_complete'] = ! ($runner['odds_history_incomplete'] ?? false);
                $pin = $pinnacle[$market][$side] ?? $this->odds(null, null, []);
                if ($bf['stale']) {
                    $bf['pct_change'] = null;
                    $data['data_gaps'][] = $market.'.'.$side.': Betfair quote is stale';
                }
                if ($bf['opening_odds'] === null || $bf['movement_history'] === [] || ! $bf['history_complete']) {
                    $data['data_gaps'][] = $market.'.'.$side.': Betfair opening/history unavailable or incomplete';
                }
                $data['data_gaps'][] = $market.'.'.$side.': Pinnacle history contains observed drop alerts only; continuous history and provider opening are not confirmed';
                $data['markets'][$market][$side] = ['match' => $data['match'], 'market' => $market, 'selection' => $side,
                    'volume_amount' => $volume['amounts'][BetfairMatchedVolume::identity($runner)] ?? null,
                    'volume_pct' => $volume['shares'][BetfairMatchedVolume::identity($runner)] ?? null, 'betfair' => $bf, 'pinnacle' => $pin];
            }
        }
        $cache?->releaseReadSnapshot();

        return $data;
    }

    private function side(string $name, string $market, array $match): ?string
    {
        $normalized = strtolower(trim($name));
        if ($market === 'match') {
            if (in_array($normalized, ['draw', 'the draw', 'tie'], true)) {
                return 'draw';
            }
            $exact = [];
            $compatible = [];
            foreach (['home' => 'team1', 'away' => 'team2'] as $side => $field) {
                $team = (string) ($match[$field] ?? '');
                if (FootballFixtureNames::team($name) !== '' && FootballFixtureNames::team($name) === FootballFixtureNames::team($team)) {
                    $exact[] = $side;
                }
                if (FootballFixtureNames::similarity($name, $team) >= 80) {
                    $compatible[] = $side;
                }
            }
            if (count($exact) === 1) {
                return $exact[0];
            }

            return count($exact) === 0 && count($compatible) === 1 ? $compatible[0] : null;
        }
        foreach ($market === 'btts' ? ['yes', 'no'] : ['over', 'under'] as $side) {
            if ($normalized === $side || str_starts_with($normalized, $side.' ')) {
                return $side;
            }
        }

        return null;
    }

    public function odds(mixed $opening, mixed $current, array $history): array
    {
        $valid = static fn ($value): bool => is_numeric($value) && is_finite((float) $value) && (float) $value > 1;
        $opening = $valid($opening) ? (float) $opening : null;
        $current = $valid($current) ? (float) $current : null;
        $points = [];
        foreach ($history as $point) {
            $at = $point['timestamp'] ?? null;
            if ($valid($point['odds'] ?? null) && is_numeric($at) && $at > 0 && $at <= now()->timestamp) {
                $points[] = ['timestamp' => (int) $at, 'time' => gmdate('c', (int) $at), 'odds' => (float) $point['odds']];
            }
        }
        usort($points, static fn (array $a, array $b): int => $a['timestamp'] <=> $b['timestamp']);

        return ['opening_odds' => $opening, 'current_odds' => $current,
            'pct_change' => $opening !== null && $current !== null ? 100 * ($current - $opening) / $opening : null, 'movement_history' => $points];
    }

    private function pinnacle(string $providerSport, string $eventId, int $kickoff): array
    {
        $id = DB::table('pinnacle_betfair_events')->where('sport', $providerSport)->where('betfair_event_id', $eventId)->pluck('pinnacle_event_id')->all();
        if ($id === []) {
            return [];
        }
        $groups = [];
        foreach (DB::table('pinnacle_drop_archives')->where('sport', $providerSport)->where('is_live', false)
            ->whereBetween('start_timestamp', [$kickoff - 3600, $kickoff + 3600])->orderBy('alerted_at')->cursor() as $archive) {
            $drop = json_decode($archive->payload, true) ?? [];
            $identity = OddsMonitorDrops::identity($drop);
            if ($identity === null || ! in_array($identity['pinnacle_event_id'], array_map('strval', $id), true)) {
                continue;
            }
            $key = $identity['market'];
            $side = $identity['selection'];
            $groups[$key][$side][] = ['timestamp' => (int) $archive->alerted_at, 'odds' => $drop['to_price'] ?? null,
                'from' => $drop['from_price'] ?? null];
        }
        $result = [];
        foreach ($groups as $market => $positions) {
            foreach ($positions as $side => $history) {
                $quote = $this->odds(null, $history[array_key_last($history)]['odds'], $history);
                $quote['last_observed_odds'] = $quote['current_odds'];
                $quote['current_odds'] = null;
                $quote['observed_at'] = $history[array_key_last($history)]['timestamp'];
                $quote['first_observed_odds'] = $history[0]['from'];
                $quote['history_complete'] = false;
                $quote['source'] = 'observed_drop_alerts';
                $quote['drop_observations'] = array_map(static fn (array $point): array => [
                    'timestamp' => $point['timestamp'], 'from_price' => $point['from'], 'to_price' => $point['odds'],
                ], $history);
                $result[$market][$side] = $quote;
            }
        }

        return $result;
    }
}
