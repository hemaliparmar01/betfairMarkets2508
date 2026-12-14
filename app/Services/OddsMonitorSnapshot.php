<?php

namespace App\Services;

use App\Http\Controllers\Users\Football\FootballController;
use App\Jobs\ResolveOddsMonitorMatches;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

class OddsMonitorSnapshot
{
    public const MARKETS = ['match', '0.5', '1.5', '2.5', '3.5', '4.5', 'btts', 'first-match', 'first-0.5', 'first-1.5'];

    public function __construct(private OddsMonitorDrops $drops) {}

    /** @return array<string, mixed> */
    public function snapshot(string $day, string $market, string $sort, string $timezone, string $sport = 'football'): array
    {
        $date = CarbonImmutable::now($timezone)->startOfDay()->addDays($day === 'tomorrow' ? 1 : 0);
        $health = Cache::store('redis')->get('Betfair:processing:'.$sport, []);
        $revision = Redis::get('OddsMonitor:revision');
        $key = 'OddsMonitor:snapshot:'.hash('sha256', json_encode([$sport, $date->toDateString(), $timezone, $market, $sort, $health['sequence'] ?? 0, $revision]));
        $result = Cache::store('redis')->get($key);
        if ($result === null) {
            $result = $this->build($date, $market, $sort, $timezone, $sport);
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
    private function build(CarbonImmutable $date, string $market, string $sort, string $timezone, string $sport): array
    {
        [$prefix, $table, $providerSport] = OddsMonitorMarkets::SPORTS[$sport];
        $cacheKey = $prefix.':matches';
        $start = $date->timestamp;
        $end = $date->addDay()->timestamp;
        $catalog = getInRedis($cacheKey, fixtureIndex: true);
        $entries = [];
        $database = DB::table($table.'_matches')->whereBetween('start_timestamp', [$start, $end - 1])->whereNotNull('betfair_match_id')->get();
        foreach ($database as $row) {
            $entries[(string) $row->betfair_match_id] = array_replace(json_decode($row->payload ?? '{}', true) ?? [], ['unique_key' => $row->unique_key, 'team1' => $row->team1, 'team2' => $row->team2,
                'betfair_match_id' => $row->betfair_match_id, 'timestamp' => $row->start_timestamp, 'result_status' => $row->result_status, 'tournament' => $row->tournament]);
        }
        $cached = $catalog['matches'] ?? getInRedis($cacheKey, readOnly: true) ?? [];
        foreach ($cached as $key => $entry) {
            $at = (int) ($entry['timestamp'] ?? 0);
            $id = (string) ($entry['betfair_match_id'] ?? '');
            if ($id !== '' && $at >= $start && $at < $end) {
                $databaseEntry = $entries[$id] ?? null;
                $entries[$id] = array_replace($databaseEntry ?? [], $entry, ['unique_key' => $entry['unique_key'] ?? $key, '_from_cache' => true]);
                if ($databaseEntry !== null) {
                    foreach (['unique_key', 'team1', 'team2', 'timestamp', 'result_status', 'tournament'] as $field) {
                        if (isset($databaseEntry[$field]) && $databaseEntry[$field] !== '') {
                            $entries[$id][$field] = $databaseEntry[$field];
                        }
                    }
                    $entries[$id]['internal_backup'] = $databaseEntry['internal_backup'] ?? null;
                    if (filled($databaseEntry['tournament_country'] ?? $databaseEntry['country'] ?? null)) {
                        $entries[$id]['tournament_country'] = $databaseEntry['tournament_country'] ?? $databaseEntry['country'];
                    }
                }
            }
        }
        $entries = array_filter($entries, static fn (array $entry): bool => (int) ($entry['timestamp'] ?? 0) + 180 > now()->timestamp
            && ($entry['result_status'] ?? '') !== 'Finished' && ! MatchBackup::isHidden($entry, $sport, now()->timestamp));
        $positions = $this->drops->positions($start, $end, $sport);
        $payload = getInRedis('Pinnacle:drops', readOnly: true) ?? [];
        $recent = array_values(array_filter($payload['signals'] ?? $payload['alerts'] ?? [], static function (array $drop) use ($start, $end, $providerSport): bool {
            $at = $drop['starts'] ?? $drop['start'] ?? 0;
            $at = is_numeric($at) ? (int) $at : (int) strtotime((string) $at);
            if ($at > 100000000000) {
                $at = intdiv($at, 1000);
            }

            return ($drop['sport'] ?? '') === $providerSport && OddsMonitorDrops::identity($drop) !== null && ($at === 0 || ($at >= $start && $at < $end && $at + 180 > now()->timestamp));
        }));
        $positions = $this->drops->merge($positions, $recent);
        $positionPayloads = array_values(array_map(static fn (array $position): array => json_decode($position['payload'], true), $positions));
        $mapped = $sport !== 'football' || $positionPayloads === [] ? $positionPayloads : app(FootballController::class)->marketActivity(['alerts' => $positionPayloads, 'signals' => $payload['signals'] ?? $recent], true, true);
        if ($sport !== 'football' && $mapped !== []) {
            $mapping = DB::table('pinnacle_betfair_events')->where('sport', $providerSport)->whereIn('pinnacle_event_id', array_map(static fn (array $drop): string => (string) (($drop['parent_id'] ?? null) ?: $drop['id']), $mapped))->pluck('betfair_event_id', 'pinnacle_event_id');
            foreach ($mapped as &$drop) {
                $event = (string) (($drop['parent_id'] ?? null) ?: $drop['id']);
                $id = $mapping[$event] ?? null;
                if ($id === null) {
                    $candidates = array_filter($entries, static fn (array $entry): bool => abs((int) ($entry['timestamp'] ?? 0) - (int) ($drop['starts'] ?? 0)) <= 3600
                        && FootballFixtureNames::similarity((string) ($entry['team1'] ?? ''), (string) ($drop['home'] ?? '')) >= 90
                        && FootballFixtureNames::similarity((string) ($entry['team2'] ?? ''), (string) ($drop['away'] ?? '')) >= 90);
                    if (count($candidates) === 1) {
                        $id = array_key_first($candidates);
                    }
                }
                if ($id !== null && isset($entries[$id])) {
                    $drop['bf_event_id'] = (string) $id;
                }
            }
            unset($drop);
        }
        $pin = [];
        $pinnacleLines = [];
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
            if ($position === null) {
                continue;
            }
            $from = $this->drops->startingOdds($position);
            if ($from === null) {
                continue;
            }
            if ($sport === 'basketball' && isset($entries[(string) $drop['bf_event_id']]) && is_numeric($identity['market'])) {
                $pinnacleLines[(string) $drop['bf_event_id']][] = $identity['market'];
            }
            if ($identity['market'] !== $market) {
                continue;
            }
            $initial = (float) $position['initial_odds'];
            $pin[(string) $drop['bf_event_id']][$identity['selection']] = ['initial' => $initial, 'last_from' => (float) ($position['last_drop_from'] ?? $drop['from_price']), 'from' => $initial, 'current' => (float) $position['latest_odds'],
                'at' => (int) $position['latest_at'], 'revision' => $position['drop_id']];
        }
        if ($sport === 'football' && $unmatched !== [] && config('services.sportsmeld.key')) {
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
            $rows = getInRedis($cacheKey, readOnly: true, matchKeys: $batch, snapshot: $catalog) ?? [];
            foreach ($rows as $row) {
                $full[(string) ($row['betfair_match_id'] ?? '')] = $row;
            }
            sportsMatchRecordCache($cacheKey, activeOnly: false)?->releaseReadSnapshot();
        }
        $type = OddsMonitorMarkets::type($market);
        $missing = array_keys(array_diff_key($entries, $full));
        if ($sport === 'football') {
            foreach ($full as $id => $row) {
                $runners = array_merge([], ...array_values($row['markets'] ?? []));
                if (isset($entries[$id]) && ! array_any($runners, static fn (array $runner): bool => OddsMonitorMarkets::matches($runner, $market, $sport))) {
                    $missing[] = $id;
                }
            }
            $missing = array_values(array_unique($missing));
        }
        $dbMarkets = $missing === [] ? collect() : DB::table($table.'_markets')->whereIn($table.'_match_unique_key', array_column(array_intersect_key($entries, array_flip($missing)), 'unique_key'))
            ->when($sport === 'football', static fn ($query) => $query->whereIn('market_type', str_starts_with($type, 'OVER_UNDER_') ? [$type, 'ALT_TOTAL_GOALS'] : [$type]))
            ->get([$table.'_match_unique_key', 'market_id', 'payload'])->groupBy($table.'_match_unique_key');
        $priority = app(FootballController::class);
        $matches = [];
        $availableMarkets = $sport === 'football' ? self::MARKETS : ['match'];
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
            if ($sport === 'football' && isset($full[$id])
                && ! array_any($runners, static fn (array $runner): bool => OddsMonitorMarkets::matches($runner, $market, $sport))) {
                foreach ($dbMarkets->get($entry['unique_key'], collect()) as $runner) {
                    $runners[] = json_decode($runner->payload, true) ?? [];
                }
            }
            $basketballTotals = [];
            if ($sport !== 'football') {
                foreach ($runners as $runner) {
                    $runnerType = $runner['marketType'] ?? '';
                    if ($runnerType === 'BOTH_TEAMS_TO_SCORE') {
                        $availableMarkets[] = 'btts';
                    }
                    $line = null;
                    if (preg_match('/^OVER_UNDER_(\d+)$/', $runnerType, $parts)) {
                        $line = (float) $parts[1] / 10;
                    } elseif ($runnerType === 'COMBINED_TOTAL') {
                        $line = preg_match('/^(?:over|under)\s+\+?(\d+(?:\.\d+)?)/i', $runner['runner'] ?? '', $parts) ? $parts[1] : ($runner['handicap'] ?? null);
                    }
                    if (is_numeric($line) && (float) $line > 0 && (float) $line <= 1000) {
                        $line = rtrim(rtrim(number_format((float) $line, 4, '.', ''), '0'), '.');
                        if ($sport === 'basketball') {
                            $basketballTotals[$line][] = $runner;
                        } else {
                            $availableMarkets[] = $line;
                        }
                    }
                }
            }
            if ($sport === 'basketball') {
                foreach ($basketballTotals as $line => $lineRunners) {
                    foreach (['over', 'under'] as $side) {
                        $candidates = array_values(array_filter($lineRunners, fn (array $runner): bool => ! in_array($runner['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)
                            && $this->selection($runner, $side, $entry)));
                        $candidates = BetfairFootballTotals::preferDedicated($candidates, OddsMonitorMarkets::type((string) $line));
                        if (count($candidates) === 1 && $this->quote($candidates[0]) !== null) {
                            $availableMarkets[] = (string) $line;
                            break;
                        }
                    }
                }
                array_push($availableMarkets, ...($pinnacleLines[$id] ?? []));
            }
            $runners = array_values(array_filter($runners, static fn (array $runner): bool => OddsMonitorMarkets::matches($runner, $market, $sport)
                && ! in_array($runner['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)));
            $sides = OddsMonitorMarkets::sides($market, $sport);
            $cells = [];
            $volumeRunners = [];
            foreach ($sides as $side) {
                $candidates = array_values(array_filter($runners, fn (array $runner): bool => $this->selection($runner, $side, $entry)));
                $candidates = BetfairFootballTotals::preferDedicated($candidates, $type);
                if ($market === 'match' && count($candidates) > 1) {
                    $preferred = $sport === 'icehockey' ? 'RT_MATCH_ODDS' : 'MATCH_ODDS';
                    $dedicated = array_values(array_filter($candidates, static fn (array $runner): bool => ($runner['marketType'] ?? '') === $preferred));
                    $candidates = $dedicated !== [] ? $dedicated : $candidates;
                }
                if (count($candidates) === 1) {
                    $volumeRunners[$side] = $candidates[0];
                }
                $cells[$side] = ['betfair' => count($candidates) === 1 ? $this->quote($candidates[0]) : null, 'pinnacle' => $pin[$id][$side] ?? null];
            }
            $volumeMarketIds = array_unique(array_column($volumeRunners, 'marketId'));
            $volumeBook = count($volumeRunners) === count($sides) && count($volumeMarketIds) === 1
                ? array_filter($runners, static fn (array $runner): bool => (string) ($runner['marketId'] ?? '') === (string) reset($volumeMarketIds)) : [];
            $volume = BetfairMatchedVolume::book($volumeBook);
            foreach ($sides as $side) {
                $runner = $volumeRunners[$side] ?? [];
                $cells[$side]['matched'] = BetfairMatchedVolume::amount($runner['matched'] ?? null);
                $cells[$side]['matched_share'] = $volume['shares'][BetfairMatchedVolume::identity($runner)] ?? null;
            }
            if ($sport === 'basketball' && is_numeric($market) && ! array_filter($cells, static fn (array $cell): bool => $cell['betfair'] !== null || $cell['pinnacle'] !== null)) {
                continue;
            }
            $country = (string) ($entry['tournament_country'] ?? $entry['country'] ?? '');
            $league = (string) ($entry['tournament'] ?? '');
            if ($sport === 'football') {
                [$country, $league] = $this->competition($country, $league);
            }
            $rank = $sport === 'football' ? $priority->footballLeaguePriority($league, $country) : 999;
            $matches[] = ['id' => (string) $id, 'home' => (string) ($entry['team1'] ?? ''), 'away' => (string) ($entry['team2'] ?? ''),
                'league' => $league, 'country' => $country, 'league_key' => $country.'|'.$league, 'priority' => $sport === 'football' ? $this->competitionPriority($country, $league, $rank) : $rank,
                'starts_at' => (int) $entry['timestamp'], 'remove_at' => (int) $entry['timestamp'] + 180,
                'matched_total' => $volume['total'], 'matched_currency' => $volume['currency'],
                'time' => CarbonImmutable::createFromTimestamp((int) $entry['timestamp'], $timezone)->format('H:i'), 'cells' => $cells];
        }
        usort($matches, static fn (array $a, array $b): int => ($sort === 'time' ? ($a['starts_at'] <=> $b['starts_at']) : 0)
            ?: ($a['priority'] <=> $b['priority']) ?: ($sort === 'league' ? strcmp($a['league_key'], $b['league_key']) : 0)
            ?: (($b['matched_total'] ?? -1) <=> ($a['matched_total'] ?? -1))
            ?: ($a['starts_at'] <=> $b['starts_at']) ?: strcmp($a['id'], $b['id']));

        if ($sport === 'basketball') {
            $lines = array_values(array_unique(array_filter($availableMarkets, 'is_numeric')));
            sort($lines, SORT_NUMERIC);
            $availableMarkets = array_merge(array_values(array_filter($availableMarkets, static fn (string $value): bool => ! is_numeric($value))), $lines);
        }

        return ['markets' => array_values(array_unique($availableMarkets)), 'sport' => $sport, 'sides' => OddsMonitorMarkets::sides($market, $sport), 'date' => $date->toDateString(), 'timezone' => $timezone, 'server_time' => now()->timestamp, 'matches' => $matches,
            'feed' => racingFeedHealth('prematch'), 'pinnacle_feed' => $payload['feeds']['prematch'] ?? ['status' => 'waiting']];
    }

    /** Normalize only recognized international competition aliases; missing country must not split the league.
     * @return array{string, string}
     */
    private function competition(string $country, string $league): array
    {
        $normalize = static fn (string $value): string => strtolower(preg_replace('/[^a-z0-9]+/i', '', Str::ascii($value)));
        $countryAliases = ['eng' => 'England', 'esp' => 'Spain', 'ita' => 'Italy', 'ger' => 'Germany', 'deu' => 'Germany',
            'fra' => 'France', 'por' => 'Portugal', 'prt' => 'Portugal', 'ned' => 'Netherlands', 'nld' => 'Netherlands',
            'tur' => 'Turkey', 'bel' => 'Belgium', 'sco' => 'Scotland', 'den' => 'Denmark'];
        $country = $countryAliases[$normalize($country)] ?? $country;
        $prefixes = ['English' => 'England', 'Spanish' => 'Spain', 'Italian' => 'Italy', 'German' => 'Germany',
            'French' => 'France', 'Portuguese' => 'Portugal', 'Dutch' => 'Netherlands', 'Turkish' => 'Turkey',
            'Belgian' => 'Belgium', 'Scottish' => 'Scotland', 'Danish' => 'Denmark'];
        foreach ($prefixes as $prefix => $canonicalCountry) {
            if (($country === '' || $normalize($country) === $normalize($canonicalCountry))
                && preg_match('/^'.preg_quote($prefix, '/').'\s+/iu', $league)) {
                $country = $canonicalCountry;
                $league = preg_replace('/^'.preg_quote($prefix, '/').'\s+/iu', '', $league);
                break;
            }
        }
        $aliases = ['Germany|Bundesliga 2' => '2. Bundesliga', 'Germany|1. Bundesliga' => 'Bundesliga',
            'Portugal|Liga Portugal' => 'Primeira Liga', 'Portugal|Liga Portugal Betclic' => 'Primeira Liga',
            'Spain|LaLiga' => 'La Liga'];
        $league = $aliases[$country.'|'.$league] ?? $league;
        $region = $normalize($country);
        $name = $normalize($league);
        $domesticMatches = [];
        foreach (config('services.pinnodds.football_priority', []) as [$canonicalCountry, $canonicalLeague, $aliases]) {
            if (! in_array($canonicalCountry, ['UEFA', 'FIFA'], true)) {
                $names = [$canonicalLeague];
                foreach ($aliases as $alias) {
                    $names[] = explode(' - ', $alias, 2)[1] ?? $alias;
                }
                if (($region === '' || $region === $normalize($canonicalCountry))
                    && in_array($name, array_map($normalize, $names), true)) {
                    $domesticMatches[$canonicalCountry.'|'.$canonicalLeague] = [$canonicalCountry, $canonicalLeague];
                }

                continue;
            }
            $validRegions = $canonicalCountry === 'UEFA' ? ['uefa', 'europe'] : ['fifa', 'world', 'international'];
            if (! in_array($region, $validRegions, true)
                && ! (in_array($region, ['', 'world', 'international'], true) && str_starts_with($name, strtolower($canonicalCountry)))) {
                continue;
            }
            $names = [$canonicalLeague];
            foreach ($aliases as $alias) {
                $names[] = explode(' - ', $alias, 2)[1] ?? $alias;
            }
            if (in_array($name, array_map($normalize, $names), true)) {
                return [$canonicalCountry, $canonicalLeague];
            }
        }

        return count($domesticMatches) === 1 ? reset($domesticMatches) : [$country, $league];
    }

    private function competitionPriority(string $country, string $league, int $fallback): int
    {
        $featured = ['FIFA|FIFA World Cup', 'UEFA|UEFA European Championship (EURO)', 'UEFA|UEFA Champions League',
            'UEFA|UEFA Europa League', 'UEFA|UEFA Conference League', 'England|Premier League', 'Spain|La Liga',
            'Italy|Serie A', 'Germany|Bundesliga', 'France|Ligue 1', 'Portugal|Primeira Liga', 'Netherlands|Eredivisie',
            'Turkey|Süper Lig', 'Belgium|Belgian Pro League', 'Scotland|Scottish Premiership', 'Greece|Super League Greece',
            'Austria|Austrian Bundesliga', 'Switzerland|Swiss Super League', 'Denmark|Danish Superliga',
            'Norway|Eliteserien', 'Sweden|Allsvenskan', 'Poland|Ekstraklasa', 'Czech Republic|Czech First League',
            'Croatia|Croatian HNL', 'Serbia|Serbian SuperLiga', 'Romania|Romanian SuperLiga', 'Ukraine|Ukrainian Premier League',
            'Israel|Israeli Premier League'];
        $rank = array_search($country.'|'.$league, $featured, true);
        if ($rank !== false) {
            return $rank;
        }
        if ($fallback === PHP_INT_MAX || $fallback === 0) {
            return PHP_INT_MAX;
        }

        return (in_array($country, ['FIFA', 'UEFA', 'World'], true) ? 2000 : 1000) + max(0, $fallback);
    }

    private function selection(array $runner, string $side, array $match): bool
    {
        $name = strtolower(trim((string) ($runner['runner'] ?? '')));

        return match ($side) {
            'home', 'away' => FootballFixtureNames::similarity($name, (string) ($match[$side === 'home' ? 'team1' : 'team2'] ?? '')) >= 80,
            'draw' => in_array($name, ['draw', 'the draw', 'tie'], true),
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
        $baseline = $runner['monitor_matched_baseline'] ?? null;
        $from = OddsMonitorBaseline::valid($baseline) ? (float) $baseline['odds'] : null;
        $lay = $runner['layOdds'] ?? null;

        return ['current' => (float) $current, 'from' => $from,
            'previous' => is_numeric($runner['previousBackOdds'] ?? null) && is_finite((float) $runner['previousBackOdds']) && (float) $runner['previousBackOdds'] > 1 ? (float) $runner['previousBackOdds'] : null,
            'lay' => is_numeric($lay) && is_finite((float) $lay) && (float) $lay > 1 ? (float) $lay : null,
            'back_size' => $runner['backSize'] ?? null, 'lay_size' => $runner['laySize'] ?? null];
    }
}
