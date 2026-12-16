<?php

namespace App\Traits;

use App\Http\Controllers\Users\Football\FootballSyncController;
use App\Models\Favorite;
use App\Models\FootballMatch;
use App\Models\PredictionVote;
use App\Services\BetfairMatchedVolume;
use App\Services\MarketActivityLiquidity;
use App\Services\MarketActivityTiming;
use App\Services\MatchBackup;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

trait FootballTrait
{
    private const LEAGUE_PRIORITY = [
        ['FIFA', ['FIFA World Cup', 'World Cup', 'World Championship']],
        ['FIFA', ['FIFA World Cup Qualifiers', 'FIFA World Cup Qualification', 'World Cup Qualifiers', 'World Cup Qualification', 'World Championship Qualification']],
        ['FIFA', ['FIFA Club World Cup', 'Club World Cup']],
        ['FIFA', ['Other Major FIFA International Competitions']],
        ['UEFA', ['UEFA European Championship (EURO)', 'UEFA European Championship', 'European Championship', 'EURO', 'UEFA EURO']],
        ['UEFA', ['EURO Qualifiers', 'EURO Qualification', 'UEFA EURO Qualifiers', 'UEFA EURO Qualification', 'UEFA European Championship Qualifiers', 'UEFA European Championship Qualification', 'European Championship Qualifiers', 'European Championship Qualification']],
        ['UEFA', ['UEFA Champions League', 'Champions League']],
        ['UEFA', ['UEFA Champions League Qualifiers', 'UEFA Champions League Qualification', 'Champions League Qualifiers', 'Champions League Qualification']],
        ['UEFA', ['UEFA Europa League', 'Europa League']],
        ['UEFA', ['UEFA Europa League Qualifiers', 'UEFA Europa League Qualification', 'Europa League Qualifiers', 'Europa League Qualification']],
        ['UEFA', ['UEFA Conference League', 'UEFA Europa Conference League', 'Conference League', 'Europa Conference League']],
        ['UEFA', ['UEFA Conference League Qualifiers', 'UEFA Conference League Qualification', 'UEFA Europa Conference League Qualifiers', 'UEFA Europa Conference League Qualification', 'Conference League Qualifiers', 'Conference League Qualification', 'Europa Conference League Qualification']],
        ['UEFA', ['UEFA Nations League', 'Nations League', 'Nations League League A', 'Nations League League B', 'Nations League League C', 'Nations League League D']],
        ['UEFA', ['UEFA Super Cup', 'European Super Cup']],
        ['England', ['Premier League', 'English Premier League']],
        ['Spain', ['La Liga', 'Spanish La Liga', 'Primera Division']],
        ['Italy', ['Serie A', 'Italian Serie A']],
        ['Germany', ['Bundesliga', '1. Bundesliga', 'German Bundesliga', 'Germany Bundesliga']],
        ['France', ['Ligue 1', 'French Ligue 1']],
        ['Portugal', ['Primeira Liga', 'Portuguese Primeira Liga', 'Liga Portugal', 'Liga Portugal Betclic']],
        ['Netherlands', ['Eredivisie', 'Dutch Eredivisie']],
        ['Turkey', ['Süper Lig', 'Turkish Super Lig']],
        ['Belgium', ['Belgian Pro League', 'Pro League', 'Jupiler Pro League', 'Belgian Jupiler Pro League']],
        ['Scotland', ['Scottish Premiership', 'Premiership']],
        ['Greece', ['Super League Greece', 'Greek Super League', 'Super League', 'Super League 1']],
        ['Austria', ['Austrian Bundesliga', 'Bundesliga']],
        ['Switzerland', ['Swiss Super League', 'Super League']],
        ['Denmark', ['Danish Superliga', 'Superliga', 'Superligaen']],
        ['Norway', ['Eliteserien', 'Norwegian Eliteserien']],
        ['Sweden', ['Allsvenskan', 'Swedish Allsvenskan']],
        ['Poland', ['Ekstraklasa']],
        ['Czech Republic', ['Czech First League', '1. Liga']],
        ['Croatia', ['Croatian HNL', 'HNL', '1. HNL']],
        ['Serbia', ['Serbian SuperLiga', 'SuperLiga']],
        ['Romania', ['Romanian SuperLiga', 'SuperLiga', 'Liga I', 'Liga 1']],
        ['Ukraine', ['Ukrainian Premier League', 'Premier League']],
        ['Israel', ['Israeli Premier League', 'Premier League', 'Ligat HaAl']],
        ['England', ['EFL Championship', 'Championship', 'English Championship']],
        ['England', ['EFL League One', 'League One', 'League 1', 'English League 1']],
        ['England', ['EFL League Two', 'League Two', 'League 2', 'English League 2']],
        ['Spain', ['LaLiga 2', 'Segunda Division']],
        ['Italy', ['Serie B', 'Italian Serie B']],
        ['Italy', ['Serie C', 'Italian Serie C']],
        ['Germany', ['2. Bundesliga', 'Bundesliga 2']],
        ['Germany', ['3. Liga']],
        ['France', ['Ligue 2', 'French Ligue 2']],
        ['France', ['Championnat National', 'National', 'National 1']],
        ['Portugal', ['Liga Portugal 2', 'Liga Portugal 2 Meu Super', 'Segunda Liga']],
        ['Netherlands', ['Eerste Divisie']],
        ['Belgium', ['Challenger Pro League', 'Belgian Challenger Pro League']],
        ['Scotland', ['Scottish Championship', 'Championship']],
        ['Greece', ['Super League 2', 'Greek Super League 2']],
        ['Austria', ['2. Liga']],
        ['Denmark', ['Danish 1st Division', '1st Division', '1. Division']],
        ['Norway', ['OBOS-ligaen', 'Norwegian OBOS-ligaen', '1. Division']],
        ['Sweden', ['Superettan', 'Swedish Superettan']],
        ['Poland', ['I Liga', 'Polish I Liga', '1. Liga']],
        ['Czech Republic', ['Czech National Football League', 'FNL', '2. Liga']],
        ['Croatia', ['Croatian First Football League', 'Prva NL', '1. NL']],
        ['Serbia', ['Serbian First League', 'Prva Liga']],
        ['Switzerland', ['Swiss Challenge League', 'Challenge League']],
        ['Brazil', ['Brasileirão Série A', 'Brazilian Serie A', 'Serie A']],
        ['Argentina', ['Argentine Primera División', 'Primera Division', 'Liga Profesional']],
        ['Mexico', ['Liga MX']],
        ['USA / Canada', ['Major League Soccer (MLS)', 'Major League Soccer', 'MLS', 'USA MLS']],
        ['Saudi Arabia', ['Saudi Pro League', 'Pro League', 'Saudi Professional League']],
        ['Japan', ['J1 League', 'J.League']],
        ['South Korea', ['K League 1']],
        ['China', ['Chinese Super League', 'Super League']],
        ['Australia', ['A-League Men', 'A-League', 'Australian A-League Men', 'Australian A-League']],
        ['South Africa', ['South African Premier Division', 'Premier Soccer League', 'Premiership']],
        ['Egypt', ['Egyptian Premier League', 'Premier League']],
        ['Morocco', ['Botola Pro', 'Botola']],
        ['UAE', ['UAE Pro League', 'Pro League', 'UAE Arabian Gulf League']],
        ['Chile', ['Chilean Primera División', 'Primera Division']],
        // ['Paraguay', ['Paraguayan Primera División', 'Division Profesional', 'Primera Division']],
        ['Uruguay', ['Uruguayan Primera División', 'Primera Division']],
    ];

    protected bool $footballHasMore = false;

    protected ?int $footballNextPage = null;

    protected bool $marketActivityHasMore = false;

    protected ?int $marketActivityNextPage = null;

    public function footballFilterPredicate(string $type): ?\Closure
    {
        $matchesFilter = null;
        switch ($type) {
            case '00_70':
                $matchesFilter = function (array $match): bool {
                    if (
                        ($match['result_status'] ?? null) !== 'Live'
                        || ! isset($match['home_score'], $match['away_score'])
                || (int) ($match['home_score'] ?? 0) !== 0
                        || (int) ($match['away_score'] ?? 0) !== 0
                    ) {
                        return false;
                    }

                    $minute = $this->calculateMinutes(
                        $match['minutes_status'] ?? $match['result_status'],
                        (int) ($match['timestamp'] ?? time()),
                        $match['result_status'],
                        $match['added_time'] ?? [],
                        $match['current_period_start_timestamp'] ?? null
                    );

                    return is_numeric($minute) ? (int) $minute >= 70 : str_starts_with((string) $minute, '90+');
                };
                break;

            case 'ht00':
                $matchesFilter = static function (array $match): bool {
                    $minuteStatus = strtolower(trim((string) ($match['minutes_status'] ?? '')));

                    return ($match['result_status'] ?? null) === 'Live'
                        && in_array($minuteStatus, ['half time', 'halftime', 'ht'], true)
                        && isset($match['home_score'], $match['away_score'])
                        && (int) ($match['home_score'] ?? 0) === 0
                        && (int) ($match['away_score'] ?? 0) === 0;
                };
                break;

            case 'fav_losing':
            case 'fav_not_winning':
                $matchesFilter = function (array $match) use ($type): bool {
                    $favoriteOdds = (float) ($match['bet365_prematch']['favorite_odds'] ?? 0);
                    $maximumOdds = $type === 'fav_losing' ? 2.10 : 1.87;

                    if (
                        ($match['result_status'] ?? null) !== 'Live'
                        || ! isset($match['home_score'], $match['away_score'])
                        || $favoriteOdds < 1.01
                        || $favoriteOdds > $maximumOdds
                    ) {
                        return false;
                    }

                    if ($type === 'fav_not_winning') {
                        $minute = $this->calculateMinutes(
                            $match['minutes_status'] ?? $match['result_status'],
                            (int) ($match['timestamp'] ?? time()),
                            $match['result_status'],
                            $match['added_time'] ?? [],
                            $match['current_period_start_timestamp'] ?? null
                        );

                        if ($minute === 'HT') {
                            $currentMinute = 45;
                        } elseif (preg_match('/^(\d+)/', (string) $minute, $minuteMatch) === 1) {
                            $currentMinute = (int) $minuteMatch[1];
                        } else {
                            return false;
                        }

                        if ($currentMinute < 29) {
                            return false;
                        }
                    }

                    $favoriteSide = $match['bet365_prematch']['favorite_side'] ?? null;
                    $homeScore = (int) ($match['home_score'] ?? 0);
                    $awayScore = (int) ($match['away_score'] ?? 0);

                    if ($favoriteSide === 'home') {
                        return $type === 'fav_losing'
                            ? $homeScore < $awayScore
                            : $homeScore <= $awayScore;
                    }

                    if ($favoriteSide === 'away') {
                        return $type === 'fav_losing'
                            ? $awayScore < $homeScore
                            : $awayScore <= $homeScore;
                    }

                    return false;
                };
                break;

            case 'prematch_drops':
                $matchesFilter = static function (array $match): bool {
                    if (($match['result_status'] ?? null) !== 'Prematch') {
                        return false;
                    }

                    if (($match['pinnacle_drop_triggered'] ?? false) === true) {
                        return true;
                    }

                    foreach (($match['markets'] ?? []) as $marketRunners) {
                        foreach (($marketRunners ?? []) as $runner) {
                            if (($runner['prematch_drop_triggered'] ?? false) === true && hasMeaningfulOpeningOdds($runner)) {
                                return true;
                            }
                        }
                    }

                    return false;
                };
                break;

            case 'market_shock':
                $shockCutoff = time() - 1200;
                $matchesFilter = static function (array $match) use ($shockCutoff): bool {
                    if (($match['result_status'] ?? null) !== 'Prematch') {
                        return false;
                    }

                    if ((int) ($match['pinnacle_market_shock_detected_at'] ?? 0) >= $shockCutoff) {
                        return true;
                    }

                    foreach (($match['markets'] ?? []) as $marketRunners) {
                        foreach (($marketRunners ?? []) as $runner) {
                            if ((int) ($runner['market_shock_detected_at'] ?? 0) >= $shockCutoff && hasMeaningfulOpeningOdds($runner)) {
                                return true;
                            }
                        }
                    }

                    return false;
                };
                break;
        }

        return $matchesFilter;
    }

    public function getFootballMatches(): array
    {
        $checkAuthAndSubscription = checkAuthAndSubscription();
        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'prematch_drops', 'market_shock', 'fav_not_winning'], true)) {
            abort_unless($checkAuthAndSubscription['display_odds'], 403, __('An active 7-day free trial or paid subscription is required to use smart filters.'));
        }

        $fixtureIndex = request()->attributes->get('football_fixture_index_disabled') ? null : getInRedis('Football:matches', fixtureIndex: true);
        $getData = $fixtureIndex['matches'] ?? getInRedis('Football:matches', readOnly: true) ?? [];
        $customerId = request()->user('customers')?->getAuthIdentifier();
        $favoriteKeys = $customerId === null ? [] : array_fill_keys(
            Favorite::query()->where('sport', 'football')->where('customer_id', $customerId)->pluck('event_key')->all(),
            true
        );

        $marketName = request()->input('market_name');
        $marketName = is_string($marketName) && $marketName !== '' ? $marketName : 'MATCH_ODDS';

        $type = null;
        if (request()->has('type')) {
            $type = request()->type;
        }

        $matchesFilter = null;

        if ($type) {
            switch ($type) {
                case 'upcoming':
                    $matchesFilter = static fn (array $match): bool => ($match['result_status'] ?? null) === 'Prematch';
                    break;

                case 'live':
                    $matchesFilter = static fn (array $match): bool => ($match['result_status'] ?? null) === 'Live';
                    break;

                case 'finished':
                    $finishedCutoff = time() - (30 * 86400);
                    $matchesFilter = static fn (array $match): bool => ($match['result_status'] ?? null) === 'Finished'
                        && (int) ($match['timestamp'] ?? 0) >= $finishedCutoff;
                    break;

                case 'by_time':
                    break;

                case 'favorites':
                    $matchesFilter = static fn (array $match): bool => isset($favoriteKeys[$match['unique_key'] ?? '']);
                    break;

                case '00_70':
                case 'ht00':
                case 'fav_losing':
                case 'fav_not_winning':
                case 'prematch_drops':
                case 'market_shock':
                    $matchesFilter = $this->footballFilterPredicate($type);
                    break;

                default:
                    break;
            }
        }

        $leaguePriorities = [];
        $getData = array_filter($getData, function (array $match) use ($type, $matchesFilter, &$leaguePriorities): bool {
            if (
                ! FootballSyncController::allowsFootballCompetition($match)
                || MatchBackup::isHidden($match, 'football')
                || ! isset($match['timestamp'])
                || ! is_numeric($match['sportsApiPro_match_id'] ?? null)
                || (int) $match['sportsApiPro_match_id'] <= 0
                || ($type !== 'finished' && ($match['result_status'] ?? null) === 'Finished')
                || ($matchesFilter !== null && ! $matchesFilter($match))
            ) {
                return false;
            }

            $tournament = (string) ($match['tournament'] ?? '');
            $country = $match['tournament_country'] ?? null;
            $leaguePriorities[$tournament][$country ?? ''] ??= $match['_fixture_priority'] ?? $this->footballLeaguePriority($tournament, $country);

            return true;
        });
        $sortByTime = $type === 'by_time';
        $groupByCompetition = in_array($type, [null, 'all'], true);
        $page = max(1, (int) request()->input('page', 1));
        $perPage = min(100, max(1, (int) request()->input('per_page', 20)));
        $offset = ($page - 1) * $perPage;
        $this->footballHasMore = count($getData) > ($offset + $perPage);
        $this->footballNextPage = $this->footballHasMore ? $page + 1 : null;
        if ($fixtureIndex !== null) {
            $ordered = [];
            foreach ($fixtureIndex['orders'][$sortByTime ? 'time' : ($groupByCompetition ? 'competition' : 'default')] as $key) {
                if (isset($getData[$key])) {
                    $ordered[] = $getData[$key];
                }
            }
            $getData = $ordered;
            unset($ordered);
        } elseif ($offset < count($getData)) {
            usort($getData, static function (array $first, array $second) use ($sortByTime, $leaguePriorities, $groupByCompetition): int {
                $timeComparison = (int) ($first['timestamp'] ?? 0) <=> (int) ($second['timestamp'] ?? 0);
                $priorityComparison = $leaguePriorities[$first['tournament'] ?? ''][$first['tournament_country'] ?? '']
                    <=> $leaguePriorities[$second['tournament'] ?? ''][$second['tournament_country'] ?? ''];
                $competitionComparison = $groupByCompetition && $priorityComparison === 0
                    ? strcmp((string) ($first['tournament_id'] ?? ($first['tournament_country'] ?? '').'|'.$first['tournament']), (string) ($second['tournament_id'] ?? ($second['tournament_country'] ?? '').'|'.$second['tournament']))
                    : 0;

                $liveComparison = (($second['result_status'] ?? null) === 'Live') <=> (($first['result_status'] ?? null) === 'Live');

                return $liveComparison ?: ($sortByTime
                    ? ($timeComparison ?: $priorityComparison)
                    : ($priorityComparison ?: $competitionComparison ?: $timeComparison));
            });
        }
        $getData = array_slice($getData, $offset, $perPage);

        $matchIds = array_values(array_unique(array_map(
            static fn (array $match): string => (string) $match['sportsApiPro_match_id'],
            $getData
        )));
        $predictionCounts = [];
        $storedPredictionVotes = [];
        $savedTimelines = collect();

        if ($matchIds !== []) {
            try {
                $savedTimelines = DB::table('football_timeline')->whereIn('match_id', $matchIds)->get(['match_id', 'timeline'])->keyBy('match_id');
            } catch (\Throwable $exception) {
                Log::warning('Football timeline read fallback unavailable', [
                    'exception' => $exception::class, 'message' => $exception->getMessage(),
                    'file' => $exception->getFile(), 'line' => $exception->getLine(),
                ]);
            }
            $countRows = PredictionVote::query()
                ->select(['match_id', 'poll', 'value'])
                ->selectRaw('COUNT(*) as total')
                ->where('sport', 'football')
                ->whereIn('match_id', $matchIds)
                ->groupBy('match_id', 'poll', 'value')
                ->get();

            foreach ($countRows as $row) {
                $predictionCounts[$row->match_id][$row->poll][$row->value] = (int) $row->total;
            }

            if ($customerId !== null) {
                $voteQuery = PredictionVote::query()
                    ->select(['match_id', 'poll', 'value'])
                    ->where('sport', 'football')
                    ->where('customer_id', $customerId)
                    ->whereIn('match_id', $matchIds);

                foreach ($voteQuery->get() as $row) {
                    $storedPredictionVotes[$row->match_id][$row->poll] = $row->value;
                }
            }
        }

        $showTimeline = in_array($type ?? 'all', ['all', 'live', 'finished', 'by_time'], true);
        $canDisplayOdds = $checkAuthAndSubscription['display_odds'];
        $liveOddsKeys = ! $showTimeline && $canDisplayOdds ? array_values(array_map(
            static fn (array $match): string => 'Football:bet365:live:'.$match['sportsApiPro_match_id'],
            array_filter($getData, static fn (array $match): bool => ($match['result_status'] ?? '') === 'Live')
        )) : [];
        $liveOddsCache = ! $showTimeline && $canDisplayOdds && $liveOddsKeys !== []
            ? Cache::store('redis')->many($liveOddsKeys)
            : [];
        $pinnacleAlerts = $canDisplayOdds && in_array($type, ['prematch_drops', 'market_shock'], true)
            ? array_column(getInRedis('Pinnacle:drops')['signals'] ?? [], null, 'alert_key')
            : [];
        $canBackfillTimeline = $showTimeline && $canDisplayOdds;
        $usesBetfairOdds = $canDisplayOdds && in_array($type, ['prematch_drops', 'market_shock'], true);
        $dataVersions = [];
        $reuse = [];
        $selectedMatches = [];
        if ($fixtureIndex !== null) {
            $knownData = request()->input('_fixture_data_versions', []);
            $knownRows = request()->input('_fixture_versions', []);
            $knownData = is_array($knownData) && count($knownData) <= 2000 ? $knownData : [];
            if (is_string($knownRows)) {
                $knownRows = strlen($knownRows) <= 131072 ? json_decode($knownRows, true) : [];
            }
            $knownRows = is_array($knownRows) && count($knownRows) <= 2000 ? $knownRows : [];
            $timeVersion = in_array($type, ['prematch_drops', 'market_shock'], true) ? time() : intdiv(time(), 60);
            $context = [app()->getLocale(), getCurrentUserTimezone(), $customerId, $checkAuthAndSubscription, $type, $marketName, $timeVersion];
            $alertVersion = $pinnacleAlerts === [] ? null : hash('xxh3', serialize($pinnacleAlerts));
            $fetchIds = [];
            foreach ($getData as $entry) {
                $id = (string) $entry['sportsApiPro_match_id'];
                $key = $entry['unique_key'];
                $dataVersions[$id] = hash('xxh3', serialize([$context, ($entry['result_status'] ?? '') === 'Live' ? time() : null, $entry['_fixture_source_version'][$showTimeline ? 'timeline' : 'odds'],
                    $savedTimelines->get($id)->timeline ?? null, $predictionCounts[$id] ?? [], $storedPredictionVotes[$id] ?? [], isset($favoriteKeys[$key]),
                    $customerId === null ? null : request()->session()->get("football_predictions.{$customerId}.{$id}.1x2"), $customerId === null ? null : request()->session()->get("football_predictions.{$customerId}.{$id}.uo"),
                    $liveOddsCache['Football:bet365:live:'.$id] ?? [], $alertVersion]));
                $league = 'competition:'.($entry['tournament_id'] ?? ($entry['tournament_country'] ?? '').'|'.$entry['tournament']);
                if ($type === 'by_time') {
                    $league .= '|'.$entry['timestamp'];
                }
                $viewKey = hash('xxh3', serialize(['users.sports.football.footballDetails', $league, $key]));
                $reuse[$id] = ! request()->boolean('append') && ($knownData[$key] ?? null) === $dataVersions[$id] && is_string($knownRows[$viewKey] ?? null);
                if (! $reuse[$id]) {
                    $fetchIds[] = $id;
                }
            }
            $selectedMatches = getInRedis('Football:matches', readOnly: true, matchIds: $fetchIds, snapshot: $fixtureIndex);
            if ($selectedMatches === null || count($selectedMatches) !== count($fetchIds)) {
                $attempt = (int) request()->attributes->get('football_fixture_index_retry', 0);
                request()->attributes->set('football_fixture_index_retry', $attempt + 1);
                if ($attempt >= 1) {
                    request()->attributes->set('football_fixture_index_disabled', true);
                }
                unset($fixtureIndex, $getData, $selectedMatches, $savedTimelines, $liveOddsCache, $pinnacleAlerts);

                return $this->getFootballMatches();
            }
            $fixtureIndex = [];
        }
        $mainArray = [];
        foreach ($getData as $data) {
            $id = (string) $data['sportsApiPro_match_id'];
            if ($fixtureIndex !== null && ! $reuse[$id]) {
                $data = $selectedMatches[$data['_fixture_cache_key']];
            }
            $tournamentName = $data['tournament'];
            $leagueKey = 'competition:'.($data['tournament_id'] ?? ($data['tournament_country'] ?? '').'|'.$tournamentName);
            if ($data['result_status'] === 'Live') {
                $leagueKey .= '|live';
            }
            if ($type === 'by_time') {
                $leagueKey .= '|'.$data['timestamp'];
            }
            if (! isset($mainArray[$leagueKey])) {
                $mainArray[$leagueKey] = [
                    'tournament_name' => $tournamentName,
                    'tournament_id' => $data['tournament_id'] ?? null,
                    'tournament_logo' => $data['tournament_logo'] ?? null,
                    'tournament_country' => $data['tournament_country'] ?? null,
                    'country_id' => $data['country_id'] ?? null,
                    'unique_key' => $data['unique_key'],
                    'status' => $data['result_status'],
                    'matches' => [],
                ];
            }
            if ($reuse[$id] ?? false) {
                $mainArray[$leagueKey]['matches'][] = ['unique_key' => $data['unique_key'], '_fixture_reuse' => true, '_fixture_data_version' => $dataVersions[$id]];

                continue;
            }
            if ($usesBetfairOdds) {
                $data = prepareMatchOddsMonitoring($data);
            }
            $matchId = (string) $data['sportsApiPro_match_id'];
            $storedTimeline = json_decode($savedTimelines->get($matchId)->timeline ?? '[]', true) ?? [];
            $storedTimeline = is_array($storedTimeline) ? $storedTimeline : [];
            app(FootballSyncController::class)->storeTimeline($data, frameType: $canBackfillTimeline && in_array($data['result_status'], ['Live', 'Finished'], true) ? 'read' : 'restore', storedTimeline: $storedTimeline);
            $timeline = $data['result_status'] === 'Prematch' ? [] : ($data['timeline'] ?? []);
            $oddsMarkets = ! $showTimeline && $canDisplayOdds
                ? $this->footballOddsMarkets($data, $type ?? 'all', $marketName, $liveOddsCache['Football:bet365:live:'.$matchId] ?? [], $pinnacleAlerts)
                : [];
            $predictionVotes = [];

            foreach (['1x2', 'uo'] as $poll) {
                $sessionKey = "football_predictions.{$customerId}.{$matchId}.{$poll}";
                $predictionVotes[$poll] = $customerId === null ? null : request()->session()->get($sessionKey);

                if ($predictionVotes[$poll] === null && isset($storedPredictionVotes[$matchId][$poll])) {
                    $predictionVotes[$poll] = $storedPredictionVotes[$matchId][$poll];
                    request()->session()->put($sessionKey, $predictionVotes[$poll]);
                }
            }

            $counts = ['home' => [], 'away' => []];
            foreach (['home', 'away'] as $side) {
                foreach (['yellow_cards', 'red_cards', 'corners'] as $stat) {
                    $group = $side.'_'.$stat;
                    $count = max(count($timeline[$group] ?? []), (int) ($timeline['reported_counts'][$group] ?? 0));
                    $data['live_stats'][$stat][$side] = ($timeline['initialized'] ?? false) || isset($timeline['reported_counts'][$group]) || $count > 0 ? $count : null;
                }
                $counts[$side] = [
                    'yellow' => $data['live_stats']['yellow_cards'][$side],
                    'total_red' => $data['live_stats']['red_cards'][$side],
                    'second_yellow' => count(array_filter($timeline[$side.'_red_cards'] ?? [], static fn (array $event): bool => ($event['incident_class'] ?? '') === 'yellowRed')),
                ];
                $counts[$side]['direct_red'] = max(0, (int) $counts[$side]['total_red'] - $counts[$side]['second_yellow']);
            }
            $matchTimeline = $this->footballTimeline($data, $timeline);
            $mainArray[$leagueKey]['matches'][] = [
                'unique_key' => $data['unique_key'],
                '_fixture_data_version' => $dataVersions[$matchId] ?? null,
                'is_favorite' => isset($favoriteKeys[$data['unique_key']]),
                'team1' => $data['team1'],
                'team2' => $data['team2'],
                'home_team_id' => $data['home_team_id'] ?? null,
                'away_team_id' => $data['away_team_id'] ?? null,
                'home_team_logo' => $data['home_team_logo'] ?? null,
                'away_team_logo' => $data['away_team_logo'] ?? null,
                'status' => $data['result_status'],
                'sportsApiPro_match_id' => $data['sportsApiPro_match_id'],
                'betfair_match_id' => $data['betfair_match_id'] ?? null,
                'home_score' => $data['home_score'] ?? null,
                'away_score' => $data['away_score'] ?? null,
                'score' => $this->getScore($data),
                'timestamp' => $data['timestamp'],
                'minutes' => $data['result_status'] === 'Prematch' ? $this->calculateMinutes('Prematch', (int) $data['timestamp'], 'Prematch') : rtrim($matchTimeline['minute_label'], "'"),
                // 'status_type' => $data['status_type'] ?? null,
                'cards' => array_map(static fn (array $counts): ?string => ($counts['total_red'] ?? 0) > 0 ? 'red' : (($counts['yellow'] ?? 0) > 0 ? 'yellow' : null), $counts),
                'card_counts' => $counts,
                'card_counts_from_timeline' => (bool) ($timeline['initialized'] ?? false),
                'card_counts_updated_at' => $timeline['incidents_updated_at'] ?? 0,
                'card_stats_updated_at' => 0,
                'last_goal' => $timeline['last_goal'] ?? null,
                'goal_highlight_until' => $timeline['goal_highlight_until'] ?? null,
                'added_time' => $data['added_time'] ?? [],
                'corners' => $data['live_stats']['corners'] ?? [],
                'live_stats' => $data['live_stats'] ?? [],
                'live_stats_meta' => $data['live_stats_meta'] ?? [],
                'statistics_periods' => $canDisplayOdds ? ($data['statistics_periods'] ?? []) : [],
                'prematch_statistics' => $canDisplayOdds ? ($data['prematch_statistics'] ?? []) : [],
                'statistics_requests' => $canDisplayOdds ? ($data['statistics_requests'] ?? []) : [],
                'predictions' => $predictionCounts[$matchId] ?? ($data['predictions'] ?? []),
                'prediction_votes' => $predictionVotes,
                'timeline' => $showTimeline ? $matchTimeline : null,
                'markets' => array_merge([], ...array_column($oddsMarkets, 'runners')),
                'odds_markets' => $oddsMarkets,
            ];
        }

        return $mainArray;
    }

    /**
     * @param  array<string, mixed>  $match
     * @param  array<string, mixed>  $liveOdds
     * @param  array<string, array<string, mixed>>  $pinnacleAlerts
     * @return list<array{source: string, label: string, runners: list<array{runner: string, currentBackOdds: ?float, previousBackOdds: ?float, odds_direction: string}>}>
     */
    private function footballOddsMarkets(array $match, string $filter, string $marketName, array $liveOdds, array $pinnacleAlerts): array
    {
        $groups = [];
        if (in_array($filter, ['prematch_drops', 'market_shock'], true)) {
            $shockCutoff = time() - 1200;
            foreach ($match['pinnacle_markets'] ?? [] as $selectionKey => $state) {
                $qualifies = $filter === 'prematch_drops'
                    ? ($state['drop_triggered'] ?? false) === true
                    : (int) ($state['shock_detected_at'] ?? 0) >= $shockCutoff;
                if (! $qualifies) {
                    continue;
                }
                $quote = array_replace($pinnacleAlerts[$state['alert_key'] ?? ''] ?? [], $state);
                $section = trim((string) ($quote['sect'] ?? ''));
                $outcome = trim((string) ($quote['outcome'] ?? ''));
                if ($section === '' || $outcome === '') {
                    continue;
                }
                $line = $quote['point'] ?? $quote['points'] ?? $quote['hdp'] ?? null;
                $label = in_array(strtolower($section), ['moneyline', 'money line', '1x2', 'match odds'], true) ? 'Match Odds / 1X2' : $section;
                if ($label !== 'Match Odds / 1X2' && is_numeric($line) && ! str_contains($label, (string) $line)) {
                    $label .= ' '.$line;
                }
                $runner = match (strtolower($outcome)) {
                    'home', '1' => $match['team1'],
                    'away', '2' => $match['team2'],
                    'draw', 'x' => 'Draw',
                    default => $outcome,
                };
                $odd = $this->footballOddsRunner($runner, $state['current_odds'] ?? null, $state['baseline_odds'] ?? $quote['from_price'] ?? null);
                if ($filter === 'prematch_drops') {
                    $odd += ['history' => oddsMovementHistory($state), 'detected_at' => $quote['alerted'] ?? $state['updated_at'] ?? null];
                } else {
                    $odd += ['detected_at' => $state['shock_detected_at'] ?? null, 'alert_id' => (string) $selectionKey];
                }
                if ($odd['currentBackOdds'] === null) {
                    continue;
                }
                $groupKey = 'pinnacle:'.strtolower($section).'|'.$line;
                $groups[$groupKey] ??= ['source' => 'Pinnacle', 'label' => $label, 'runners' => []];
                $groups[$groupKey]['runners'][] = $odd;
            }
            foreach ($match['markets'] ?? [] as $runners) {
                $qualifies = array_any($runners, static fn (array $runner): bool => $filter === 'prematch_drops'
                    ? ($runner['prematch_drop_triggered'] ?? false) === true
                    : (int) ($runner['market_shock_detected_at'] ?? 0) >= $shockCutoff);
                if (! $qualifies) {
                    continue;
                }
                usort($runners, static fn (array $first, array $second): int => (int) ($first['sortPriority'] ?? 0) <=> (int) ($second['sortPriority'] ?? 0));
                $first = $runners[0];
                $groups[] = [
                    'source' => 'Betfair',
                    'label' => ($first['marketType'] ?? '') === 'MATCH_ODDS' ? 'Match Odds / 1X2' : ($first['name'] ?? str_replace('_', ' ', $first['marketType'] ?? 'Market')),
                    'runners' => array_map(fn (array $runner): array => $this->footballOddsRunner(
                        (string) ($runner['runner'] ?? 'Selection'),
                        $runner['currentBackOdds'] ?? $runner['backOdds'] ?? null,
                        $runner['initialBackOdds'] ?? null
                    ) + ($filter === 'prematch_drops' ? ['history' => oddsMovementHistory($runner), 'detected_at' => $runner['prematch_drop_detected_at'] ?? null] : [
                        'detected_at' => $runner['market_shock_detected_at'] ?? null,
                        'alert_id' => implode('|', [$runner['marketId'] ?? '', $runner['marketType'] ?? '', $runner['runnerId'] ?? $runner['runner'] ?? '', $runner['handicap'] ?? 0]),
                    ]), $runners),
                ];
            }
            $outcomeOrder = [strtolower(trim($match['team1'])) => 0, 'draw' => 1, 'the draw' => 1, 'x' => 1, strtolower(trim($match['team2'])) => 2];
            foreach ($groups as &$group) {
                if ($group['label'] === 'Match Odds / 1X2') {
                    usort($group['runners'], static fn (array $first, array $second): int => ($outcomeOrder[strtolower(trim($first['runner']))] ?? 3)
                        <=> ($outcomeOrder[strtolower(trim($second['runner']))] ?? 3));
                }
            }
            unset($group);

            return array_values($groups);
        }

        if ($marketName !== 'MATCH_ODDS') {
            return [];
        }
        $runners = [];
        if (($match['result_status'] ?? '') === 'Live') {
            $market = array_find($liveOdds['markets'] ?? [], static fn (array $market): bool => (int) ($market['market_id'] ?? 0) === 1
                && in_array(strtolower((string) ($market['period'] ?? 'full-time')), ['full-time', 'full time'], true));
            if ($market === null) {
                if (empty($match['betfair_match_id']) || in_array($match['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true)) {
                    return [];
                }

                $matchOdds = [];
                foreach ($match['markets'] ?? [] as $marketRunners) {
                    if (($marketRunners[array_key_first($marketRunners)]['marketType'] ?? null) !== 'MATCH_ODDS') {
                        continue;
                    }
                    if ($matchOdds !== [] || array_any($marketRunners, static fn (array $runner): bool => in_array($runner['market_status'] ?? 'OPEN', ['SUSPENDED', 'CLOSED'], true))) {
                        return [];
                    }
                    $matchOdds = $marketRunners;
                }

                foreach ($matchOdds as $runner) {
                    $feed = $runner['liquidity_feed'] ?? null;
                    $quoteTime = (float) ($runner['odds_history_processed_at'] ?? $runner['liquidity_updated_at'] ?? 0);
                    if ($feed !== 'live' && ($feed !== null || $quoteTime < (int) ($match['timestamp'] ?? PHP_INT_MAX))) {
                        continue;
                    }
                    $odds = $this->footballOddsRunner(
                        (string) ($runner['runner'] ?? ''),
                        $runner['currentBackOdds'] ?? $runner['backOdds'] ?? null,
                        hasMeaningfulOpeningOdds($runner) ? $runner['initialBackOdds'] : null,
                    );
                    if ($odds['runner'] !== '' && $odds['currentBackOdds'] !== null) {
                        $runners[] = $odds;
                    }
                }

                if ($runners !== []) {
                    return [['source' => 'Betfair', 'label' => 'Live · Match Odds / 1X2', 'runners' => $runners]];
                }

                return [];
            }
            $choices = array_column($market['choices'] ?? [], null, 'name');
            foreach (['1' => $match['team1'], 'X' => 'Draw', '2' => $match['team2']] as $selection => $name) {
                $choice = $choices[$selection] ?? [];
                $opening = $choice['opening_odds'] ?? [];
                $runners[] = $this->footballOddsRunner($name, ($market['suspended'] ?? false) ? null : ($choice['decimal_odds'] ?? null), hasMeaningfulOpeningOdds($opening) ? $opening['initialBackOdds'] : null);
            }
        } else {
            $quote = $match['bet365_prematch'] ?? [];
            if ((int) ($quote['bookmaker_id'] ?? 0) !== 126) {
                return [];
            }
            foreach (['home_odds' => $match['team1'], 'draw_odds' => 'Draw', 'away_odds' => $match['team2']] as $key => $name) {
                $runners[] = $this->footballOddsRunner($name, $quote[$key] ?? null, $quote['opening_odds'][$key]['initialBackOdds'] ?? null);
            }
        }

        return [['source' => 'bet365', 'label' => ($match['result_status'] === 'Live' ? 'Live' : 'Pre-match').' · Match Odds / 1X2', 'runners' => $runners]];
    }

    /** @return array{runner: string, currentBackOdds: ?float, previousBackOdds: ?float, odds_direction: string} */
    private function footballOddsRunner(string $name, mixed $current, mixed $previous): array
    {
        $current = is_numeric($current) && is_finite((float) $current) && (float) $current > 1 ? (float) $current : null;
        $previous = is_numeric($previous) && is_finite((float) $previous) && (float) $previous > 1 ? (float) $previous : null;

        return [
            'runner' => $name, 'currentBackOdds' => $current, 'previousBackOdds' => $previous,
            'odds_direction' => $current === null || $previous === null || $current === $previous ? 'same' : ($current < $previous ? 'down' : 'up'),
        ];
    }

    public function footballLeaguePriority(string $tournament, ?string $country = null): int
    {
        $normalize = static fn (string $name): string => strtolower((string) preg_replace('/[^a-z0-9]+/i', '', Str::ascii($name)));
        $country = $normalize($country ?? '');
        $name = $normalize($tournament);
        if ($name === '') {
            return PHP_INT_MAX;
        }

        if (preg_match('/^(?:europe)?(?:uefa)?nationsleague(?:league)?([a-d])(?:(?:group|gr)\d+)?$/D', $name, $division)
            && (str_contains($name, 'uefa') || in_array($country, ['', 'europe', 'uefa', 'world', 'international'], true))) {
            return ord($division[1]) - ord('a') - 5;
        }
        if (in_array($name, ['uefanationsleague', 'nationsleague'], true)
            && ($name === 'uefanationsleague' || in_array($country, ['europe', 'uefa'], true))) {
            return -1;
        }

        static $priorities = null;
        if ($priorities === null) {
            $countryAliases = [
                'FIFA' => ['World', 'International'], 'UEFA' => ['Europe'], 'World' => ['International', 'FIFA'],
                'England' => ['ENG'], 'Spain' => ['ESP', 'España'], 'Italy' => ['ITA', 'Italia'],
                'Germany' => ['GER', 'DEU', 'Deutschland'], 'France' => ['FRA'], 'Portugal' => ['POR', 'PRT'],
                'Netherlands' => ['NED', 'NLD', 'Holland'], 'Turkey' => ['TUR', 'Türkiye'],
                'Belgium' => ['BEL'], 'Scotland' => ['SCO'], 'Greece' => ['GRE', 'GRC'], 'Austria' => ['AUT'],
                'Switzerland' => ['SUI', 'CHE'], 'Denmark' => ['DEN', 'DNK'], 'Norway' => ['NOR'], 'Sweden' => ['SWE'],
                'Poland' => ['POL'], 'Czech Republic' => ['Czechia', 'CZE'], 'Croatia' => ['CRO', 'HRV'],
                'Serbia' => ['SRB'], 'Romania' => ['ROU'], 'Ukraine' => ['UKR'], 'Israel' => ['ISR'],
                'Brazil' => ['BRA'], 'Argentina' => ['ARG'], 'Mexico' => ['MEX'],
                'USA / Canada' => ['USA', 'US', 'United States', 'United States of America', 'Canada', 'CAN'],
                'Saudi Arabia' => ['KSA', 'SAU'], 'Japan' => ['JPN'],
                'South Korea' => ['KOR', 'Korea Republic', 'Republic of Korea'], 'China' => ['CHN', 'China PR', 'PR China'],
                'Australia' => ['AUS'], 'South Africa' => ['RSA', 'ZAF'], 'Egypt' => ['EGY'], 'Morocco' => ['MAR'],
                'UAE' => ['United Arab Emirates', 'ARE'], 'Chile' => ['CHI', 'CHL'], 'Paraguay' => ['PAR', 'PRY'], 'Uruguay' => ['URU', 'URY'],
            ];
            $priorities = [];
            $aliases = [];
            foreach (self::LEAGUE_PRIORITY as [$competitionCountry, $leagues]) {
                $aliases[$competitionCountry][$normalize($leagues[0])] = $leagues;
            }
            foreach (config('services.pinnodds.football_priority', []) as $rank => [$competitionCountry, $competition, $providerAliases]) {
                $leagues = [$competition, ...($aliases[$competitionCountry][$normalize($competition)] ?? [])];
                foreach ($providerAliases as $providerAlias) {
                    $parts = explode(' - ', $providerAlias, 2);
                    if (isset($parts[1])) {
                        $leagues[] = $parts[1];
                    }
                }
                foreach ([$competitionCountry, ...($countryAliases[$competitionCountry] ?? [])] as $countryAlias) {
                    $countryKey = $normalize($countryAlias);
                    foreach ($leagues as $league) {
                        $priorities[$countryKey][$normalize($league)] = $rank + 1;
                    }
                }
                if ($competitionCountry === 'UEFA') {
                    foreach ($leagues as $league) {
                        $leagueKey = $normalize($league);
                        if (str_starts_with($leagueKey, 'uefa')) {
                            $priorities['world'][$leagueKey] = $rank + 1;
                            $priorities['international'][$leagueKey] = $rank + 1;
                        }
                    }
                }
            }
        }

        return $priorities[$country][$name] ?? (preg_match('/uefa|fifa|friendl/', $name) ? 0 : PHP_INT_MAX);
    }

    public function footballTimeline(array $match, array $timeline): array
    {
        $clock = $timeline['clock'] ?? [];
        $finished = ($match['result_status'] ?? '') === 'Finished' || ($clock['finished'] ?? false);
        $clockCode = strtoupper((string) ($clock['status_code'] ?? ''));
        $clockStatus = match ($clockCode) {
            '6' => '1st half',
            '7' => '2nd half',
            '31', 'HT' => 'Half Time',
            default => null,
        };
        $matchStatus = $match['minutes_status'] ?? $match['result_status'];
        $phases = ['1st half' => 1, 'Half Time' => 2, '2nd half' => 3];
        $matchPeriodStart = (int) ($match['current_period_start_timestamp'] ?? 0);
        $clockPeriodStart = (int) ($clock['period_start'] ?? 0);
        $useClock = $clockStatus !== null && (! isset($phases[$matchStatus])
            || ($clockPeriodStart >= $matchPeriodStart && ($phases[$clockStatus] > $phases[$matchStatus] || ($matchPeriodStart === 0 && $clockPeriodStart > 0 && $phases[$clockStatus] === $phases[$matchStatus]))));
        $minuteStatus = $useClock ? $clockStatus : $matchStatus;
        $periodStart = $useClock ? $clockPeriodStart : $matchPeriodStart;
        $live = ! $finished && (($match['result_status'] ?? '') === 'Live' || ($clock['status_type'] ?? '') === 'inprogress' || $clockStatus !== null);
        $minuteLabel = (string) $this->calculateMinutes($minuteStatus, (int) $match['timestamp'], $finished ? 'Finished' : ($live ? 'Live' : 'Prematch'), $match['added_time'] ?? [], $periodStart ?: null);
        $halfTime = $minuteLabel === 'HT';
        $running = $live && ! $halfTime && in_array($minuteStatus, ['1st half', '2nd half'], true)
            && $periodStart > 0 && ! in_array($clock['status_type'] ?? '', ['interrupted', 'willcontinue', 'postponed', 'suspended'], true);
        $periodLimit = $minuteStatus === '2nd half' ? 90 : 45;
        $minute = 0;
        if ($finished) {
            $minute = 90;
            $minuteLabel = 'FT';
        } elseif ($halfTime) {
            $minute = 45;
        } elseif ($live) {
            if (preg_match('/^(\d+)(?:\+(\d+))?/', $minuteLabel, $parts)) {
                $minute = (int) $parts[1] + (int) ($parts[2] ?? 0);
            }
            if ($useClock && $periodStart > 0) {
                $initial = (int) ($clock['initial'] ?? ($minuteStatus === '2nd half' ? 2700 : 0));
                $minute = max(0, (int) floor(((int) ($clock['paused_at'] ?? time()) - $periodStart + $initial) / 60));
                $periodLimit = (int) (($clock['max'] ?? ($minuteStatus === '2nd half' ? 5400 : 2700)) / 60);
            }
            if ($minute > 45 && ! str_starts_with($minuteLabel, '45+')) {
                $periodLimit = max(90, $periodLimit);
            }
            if ($periodStart <= 0) {
                $minute = max(0, (int) floor((float) ($clock['initial'] ?? 0) / 60));
            }
            $minuteLabel = $periodStart <= 0 && $minute === 0 ? __('Live') : ($minute > $periodLimit ? $periodLimit.'+'.($minute - $periodLimit) : (string) $minute);
        } else {
            $minuteLabel = __('Not started');
        }
        $announcedAdded = $match['added_time'][$periodLimit === 45 ? 'first_half' : 'second_half'] ?? null;
        $confirmedLimit = $periodLimit + (is_numeric($announcedAdded) ? max(0, (int) $announcedAdded) : 0);
        if ($live && ! $halfTime && $minute >= $confirmedLimit) {
            $minute = $confirmedLimit;
            $minuteLabel = $periodLimit.(is_numeric($announcedAdded) ? '+'.max(0, (int) $announcedAdded) : '+');
            $running = false;
        }
        $events = array_values($timeline['events'] ?? []);
        foreach (['home', 'away'] as $side) {
            foreach (['goals' => 'goal', 'yellow_cards' => 'yellow', 'red_cards' => 'red', 'corners' => 'corner'] as $suffix => $kind) {
                foreach ($timeline[$side.'_'.$suffix] ?? [] as $event) {
                    $events[] = array_replace($event, ['kind' => $kind, 'is_home' => $side === 'home']);
                }
            }
        }
        $unplacedCards = $timeline['unplaced_card_counts'] ?? [];
        foreach (['home', 'away'] as $side) {
            foreach (['yellow' => 'yellow_cards', 'red' => 'red_cards'] as $kind => $suffix) {
                $unplacedCards[$side][$kind] = max($unplacedCards[$side][$kind] ?? 0, (int) ($timeline['reported_counts'][$side.'_'.$suffix] ?? 0) - count($timeline[$side.'_'.$suffix] ?? []));
            }
        }
        foreach ($unplacedCards as $side => $cards) {
            foreach ($cards as $kind => $count) {
                for ($index = 0; $index < $count; $index++) {
                    $events[] = [
                        'id' => 'stats-'.$side.'-'.$kind.'-'.$index,
                        'kind' => $kind,
                        'minute' => 0, 'added_time' => 0, 'seconds' => 0, 'time_known' => false,
                        'is_home' => $side === 'home', 'source' => 'statistics',
                        'player' => '', 'player_surname' => '', 'home_score' => null, 'away_score' => null,
                    ];
                }
            }
        }
        usort($events, static fn (array $first, array $second): int => ($first['seconds'] <=> $second['seconds']) ?: strcmp($first['id'], $second['id']));
        $goalsPending = false;
        if (isset($match['home_score'], $match['away_score'])) {
            $confirmedGoals = ['home' => (int) $match['home_score'], 'away' => (int) $match['away_score']];
            foreach ($events as $event) {
                if ($event['kind'] !== 'goal' || ($event['source'] ?? '') === 'score') {
                    continue;
                }
                $side = $event['is_home'] ? 'home' : 'away';
                $confirmedGoals[$side]--;
            }
            $goalsPending = $confirmedGoals['home'] > 0 || $confirmedGoals['away'] > 0;
        }
        $duration = max(90, $minute, $confirmedLimit);
        foreach ($events as $event) {
            $duration = max($duration, ($event['minute'] ?: (int) floor($event['seconds'] / 60)) + $event['added_time']);
        }
        $lanes = ['home' => [], 'away' => []];
        $untimedEvents = ['home' => [], 'away' => []];
        foreach ($events as &$event) {
            $event['time_known'] = $event['time_known'] ?? ($event['minute'] > 0 || $event['added_time'] > 0 || $event['seconds'] > 0);
            if ($event['minute'] === 0 && $event['added_time'] === 0 && $event['seconds'] > 0) {
                $event['minute'] = (int) floor($event['seconds'] / 60);
            }
            $event['left'] = $event['time_known'] ? min(100, max(0, ($event['minute'] + $event['added_time']) / $duration * 100)) : null;
            $event['end_offset'] = null;
            $side = $event['is_home'] ? 'home' : 'away';
            $lane = 0;
            if ($event['time_known']) {
                while (isset($lanes[$side][$lane]) && $event['left'] - $lanes[$side][$lane] < 4) {
                    $lane++;
                }
                $lanes[$side][$lane] = $event['left'];
            }
            $event['lane'] = $lane;
            $displayMinute = min(90, $event['minute']);
            $added = $event['added_time'] + max(0, $event['minute'] - 90);
            $event['minute_label'] = $event['time_known'] ? (! empty($event['time_estimated']) ? '~' : '').$displayMinute.($added > 0 ? '+'.$added : '')."'" : '';
            $event['label'] = match ($event['kind']) {
                'goal' => __('Goal'),
                'yellow' => __('Yellow card'),
                'corner' => __('Corner'),
                default => __('Red card'),
            };
            $event['player'] = trim((string) ($event['player'] ?? ''));
            $playerParts = $event['player'] !== '' ? preg_split('/\s+/u', $event['player']) : [];
            $event['player_surname'] = trim((string) ($event['player_surname'] ?? '')) ?: ($playerParts !== [] ? end($playerParts) : '');
            if (! $event['time_known']) {
                $untimedEvents[$side][] = $event;
            }
        }
        unset($event);

        return [
            'events' => $events,
            'untimed_events' => $untimedEvents,
            'goals_pending' => $goalsPending,
            'height' => 56 + max(0, count($lanes['home']) - 1, count($lanes['away']) - 1) * 28,
            'duration' => $duration,
            'minute' => $minute,
            'minute_label' => $minuteLabel.($live && ! $halfTime && preg_match('/^\d+(?:\+\d+)?$/', $minuteLabel) === 1 ? "'" : ''),
            'period_limit' => $periodLimit,
            'clock_limit' => $confirmedLimit,
            'progress' => $finished ? 100 : min(100, max(0, $minute / $duration * 100)),
            'running' => $running,
            'seconds_into_minute' => $running ? max(0, time() - ($periodStart ?: (int) $match['timestamp'])) % 60 : 0,
            'calculated_at' => time(),
            'finished' => $finished,
        ];
    }

    public function calculateMinutes(?string $minute_status, int $timestamp, string $result_status, array $added_time = [], ?int $current_period_start_timestamp = null)
    {
        $currentTimezone = getCurrentUserTimezone();
        if ($minute_status == 'Prematch' || $result_status == 'Prematch') {
            if (Carbon::now($currentTimezone)->format('Y-m-d') == Carbon::parse($timestamp)->timezone($currentTimezone)->format('Y-m-d')) {
                $time = Carbon::parse($timestamp)->timezone($currentTimezone)->format('H:i');
            } else {
                $time = Carbon::parse($timestamp)->timezone($currentTimezone)->format('d M H:i');
            }

            return $time;
        }

        if ($minute_status == 'Finished' || $result_status == 'Finished') {
            return 'FT';
        }

        if ($minute_status === 'Half Time' && $result_status === 'Live') {
            return 'HT';
        }

        if (! in_array($minute_status, ['Live', '1st half', '2nd half'], true) || $result_status != 'Live') {
            return null;
        }

        $elapsedMinutes = max(0, (int) floor((time() - $timestamp) / 60));
        $periodElapsedMinutes = $current_period_start_timestamp !== null && $current_period_start_timestamp > 0
            ? max(0, (int) floor((time() - $current_period_start_timestamp) / 60))
            : null;

        $isExplicitSecondHalf = $minute_status === '2nd half';

        if ($minute_status == '2nd half') {
            $currentMinute = $isExplicitSecondHalf && $periodElapsedMinutes !== null
                ? 45 + $periodElapsedMinutes
                : 45;
            if ($currentMinute > 90) {
                $extraMinutes = $added_time['second_half'] ?? ($currentMinute - 90);

                return "90+{$extraMinutes}";
            }

            return $currentMinute;
        }

        $firstHalfElapsedMinutes = $minute_status === '1st half' && $periodElapsedMinutes !== null
            ? $periodElapsedMinutes
            : $elapsedMinutes;

        if ($minute_status == 'Live' && $firstHalfElapsedMinutes > 45) {
            $extraMinutes = $added_time['first_half'] ?? null;

            return $extraMinutes === null ? '45+' : "45+{$extraMinutes}";
        }

        if ($firstHalfElapsedMinutes > 45) {
            $extraMinutes = $added_time['first_half'] ?? null;

            return $extraMinutes === null ? '45+' : "45+{$extraMinutes}";
        }

        return $firstHalfElapsedMinutes;
    }

    public function getScore(array $match)
    {
        if (in_array($match['result_status'], ['Live', 'Finished'], true)) {
            return isset($match['home_score'], $match['away_score']) ? $match['home_score'].' - '.$match['away_score'] : '—';
        } else {
            return '-';
        }
    }

    public function getAllMarkets()
    {
        $sportMarkets = [
            'default' => 'MATCH_ODDS',
            'options' => [
                [
                    'value' => 'MATCH_ODDS',
                    'label' => 'Match Odds / 1X2',
                    'oddsCount' => 3,
                ],
                [
                    'value' => 'OVER_UNDER_25',
                    'label' => 'Under/Over 2.5',
                    'oddsCount' => 2,
                ],
                [
                    'value' => 'OVER_UNDER_05',
                    'label' => 'Under/Over 0.5',
                    'oddsCount' => 2,
                ],
                [
                    'value' => 'OVER_UNDER_15',
                    'label' => 'Under/Over 1.5',
                    'oddsCount' => 2,
                ],
                [
                    'value' => 'OVER_UNDER_35',
                    'label' => 'Under/Over 3.5',
                    'oddsCount' => 2,
                ],
                [
                    'value' => 'BOTH_TEAMS_TO_SCORE',
                    'label' => 'Both Teams To Score',
                    'oddsCount' => 2,
                ],
            ],
        ];

        return $sportMarkets;
    }

    public function getFootballMatchDetail(string $matchId): ?array
    {
        $match = null;

        // foreach ((getVisibleSportsMatches('Football:matches') ?? []) as $candidate) {
        //     if (
        //         (string) ($candidate['sportsApiPro_match_id'] ?? '') === $matchId
        //     ) {
        //         $match = $candidate;
        //         break;
        //     }
        // }
        $match = array_find(getInRedis('Football:matches', matchIds: [$matchId]) ?? [], static fn (array $candidate): bool => (string) ($candidate['sportsApiPro_match_id'] ?? '') === $matchId && ! MatchBackup::isHidden($candidate, 'football'));

        if ($match === null) {
            $storedMatch = FootballMatch::query()
                ->with('markets')
                ->where('sports_api_pro_match_id', $matchId)
                ->first();

            if ($storedMatch !== null) {
                $match = array_replace($storedMatch->payload ?? [], [
                    'unique_key' => $storedMatch->unique_key,
                    'sportsApiPro_match_id' => $storedMatch->sports_api_pro_match_id,
                    'betfair_match_id' => $storedMatch->betfair_match_id,
                    'team1' => $storedMatch->team1,
                    'team2' => $storedMatch->team2,
                    'tournament' => $storedMatch->tournament,
                    'result_status' => $storedMatch->result_status,
                    'minutes_status' => $storedMatch->minutes_status,
                    'timestamp' => $storedMatch->start_timestamp,
                    'data_sync_complete' => $storedMatch->data_sync_complete,
                    'markets' => [],
                ]);

                foreach ($storedMatch->markets->sortBy('sort_priority') as $storedMarket) {
                    $match['markets'][$storedMarket->market_id.'_'.$storedMarket->market_type][] = $storedMarket->payload;
                }

                foreach (['home_team_logo' => 'home_team_id', 'away_team_logo' => 'away_team_id'] as $logoKey => $teamIdKey) {
                    $teamId = (int) ($match[$teamIdKey] ?? 0);
                    $localImages = $teamId > 0 ? glob(public_path("images/football/teams/{$teamId}.*")) : [];

                    if ($localImages !== false && isset($localImages[0]) && is_file($localImages[0])) {
                        $match[$logoKey] = '/images/football/teams/'.basename($localImages[0]);
                    }
                }
            }
        }

        if ($match === null) {
            return null;
        }

        if (! FootballSyncController::allowsFootballCompetition($match) || MatchBackup::isHidden($match, 'football')) {
            return null;
        }
        // $match = prepareMatchOddsMonitoring($match);
        // $marketLabels = [];
        // foreach ($this->getAllMarkets()['options'] as $option) {
        //     $marketLabels[$option['value']] = $option['label'];
        // }

        $markets = [];
        foreach (($match['markets'] ?? []) as $marketRunners) {
            if (! is_array($marketRunners)) {
                continue;
            }

            foreach ($marketRunners as $runner) {
                $marketType = $runner['marketType'] ?? null;
                // if (! isset($marketLabels[$marketType])) {
                //     continue;
                // }

                $currentOdds = (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0);
                // if ($currentOdds <= 0) {
                //     continue;
                // }

                $initialOdds = (float) ($runner['initialBackOdds'] ?? 0);
                // $history = $runner['backOddsHistory'] ?? [];

                $markets[$marketType] ??= [
                    'type' => $marketType,
                    'label' => $runner['name'],
                    'runners' => [],
                ];
                $markets[$marketType]['runners'][] = [
                    'runner_id' => $runner['runnerId'] ?? null,
                    'match_id' => (int) $matchId,
                    'market_id' => $runner['marketId'] ?? null,
                    'history' => oddsMovementHistory($runner),
                    'history_incomplete' => (bool) ($runner['odds_history_incomplete'] ?? false),
                    'name' => $runner['runner'] ?? 'Selection',
                    'initial_back_odds' => $initialOdds,
                    'current_back_odds' => $currentOdds,
                    'direction' => $initialOdds > 1 ? $currentOdds <=> $initialOdds : 0,
                    'change_percent' => $initialOdds > 0
                        ? (($currentOdds - $initialOdds) / $initialOdds) * 100
                        : 0,
                    // 'history' => count($history) > 12
                    //     ? array_merge([$history[0]], array_slice($history, -11))
                    //     : $history,
                ];
            }
        }
        // dump($markets);

        // $orderedMarkets = [];
        // foreach (array_keys($marketLabels) as $marketType) {
        //     if (isset($markets[$marketType])) {
        //         $orderedMarkets[] = $markets[$marketType];
        //     }
        // }

        return [
            'id' => $matchId,
            'team1' => $match['team1'],
            'team2' => $match['team2'],
            'home_team_logo' => $match['home_team_logo'] ?? null,
            'away_team_logo' => $match['away_team_logo'] ?? null,
            'tournament' => $match['tournament'] ?? '',
            'status' => $match['result_status'],
            'score' => $this->getScore($match),
            'minutes' => $this->calculateMinutes(
                $match['minutes_status'] ?? $match['result_status'],
                (int) $match['timestamp'],
                $match['result_status'],
                $match['added_time'] ?? [],
                $match['current_period_start_timestamp'] ?? null
            ),
            'timestamp' => (int) $match['timestamp'],
            'markets' => $markets,
        ];
    }

    public function getMarketActivites()
    {
        $index = request()->attributes->get('market_activity_legacy') ? null : getInRedis('Football:matches', fixtureIndex: true, marketActivityIndex: true);
        if (($index['market_activity'] ?? null) !== 1) {
            $index = null;
        }
        $getData = $index['matches'] ?? getInRedis('Football:matches', readOnly: true) ?? [];
        if (request()->filled('match')) {
            $matchId = (string) request()->query('match');
            if (isset($index['ids'][$matchId])) {
                $key = $index['ids'][$matchId];
                $getData = [$key => $getData[$key]];
            } else {
                $getData = array_filter($getData, static fn (array $match): bool => (string) ($match['sportsApiPro_match_id'] ?? '') === $matchId);
            }
        }
        $getData = array_filter($getData, static fn (array $match): bool => ($match['result_status'] ?? '') === 'Prematch' && (int) ($match['timestamp'] ?? 0) > time());
        $now = time();
        $getData = array_filter($getData, static fn (array $match): bool => MarketActivityTiming::matchesStartWindow((int) $match['timestamp'], $now));
        $type = request()->input('type', 'all');

        switch ($type) {
            case 'live':
                $getData = array_filter($getData, static fn (array $match): bool => ($match['result_status'] ?? null) === 'Live');
                break;

            case 'upcoming':
                $getData = array_filter($getData, static fn (array $match): bool => ($match['result_status'] ?? null) === 'Prematch');
                break;

            case 'favorites':
                $customerId = request()->user('customers')?->getAuthIdentifier();
                $favoriteKeys = $customerId === null ? [] : array_fill_keys(
                    Favorite::query()->where('sport', 'football')->where('customer_id', $customerId)->pluck('event_key')->all(),
                    true
                );
                $getData = array_filter(
                    $getData,
                    static fn (array $match): bool => isset($favoriteKeys[$match['unique_key'] ?? ''])
                );
                break;

            case 'ht00':
                $getData = array_filter($getData, static function (array $match): bool {
                    $minuteStatus = strtolower(trim((string) ($match['minutes_status'] ?? '')));

                    return ($match['result_status'] ?? null) === 'Live'
                        && in_array($minuteStatus, ['half time', 'halftime', 'ht'], true)
                            && isset($match['home_score'], $match['away_score'])
                        && (int) ($match['home_score'] ?? 0) === 0
                        && (int) ($match['away_score'] ?? 0) === 0;
                });
                break;

            case '00_70':
                $getData = array_filter($getData, function (array $match): bool {
                    if (
                        ($match['result_status'] ?? null) !== 'Live'
                        || ! isset($match['home_score'], $match['away_score'])
                        || (int) ($match['home_score'] ?? 0) !== 0
                        || (int) ($match['away_score'] ?? 0) !== 0
                    ) {
                        return false;
                    }

                    $minute = $this->calculateMinutes(
                        $match['minutes_status'] ?? $match['result_status'],
                        (int) ($match['timestamp'] ?? time()),
                        $match['result_status'],
                        $match['added_time'] ?? [],
                        $match['current_period_start_timestamp'] ?? null
                    );

                    return is_numeric($minute) ? (int) $minute >= 70 : str_starts_with((string) $minute, '90+');
                });
                break;

            case 'fav_losing':
            case 'fav_not_winning':
                $getData = array_filter($getData, function (array $match) use ($type): bool {
                    $favoriteOdds = (float) ($match['bet365_prematch']['favorite_odds'] ?? 0);
                    $maximumOdds = $type === 'fav_losing' ? 2.10 : 1.87;

                    if (
                        ($match['result_status'] ?? null) !== 'Live'
                        || ! isset($match['home_score'], $match['away_score'])
                            || $favoriteOdds < 1.01
                        || $favoriteOdds > $maximumOdds
                    ) {
                        return false;
                    }

                    if ($type === 'fav_not_winning') {
                        $minute = $this->calculateMinutes(
                            $match['minutes_status'] ?? $match['result_status'],
                            (int) ($match['timestamp'] ?? time()),
                            $match['result_status'],
                            $match['added_time'] ?? [],
                            $match['current_period_start_timestamp'] ?? null
                        );

                        if ($minute === 'HT') {
                            $currentMinute = 45;
                        } elseif (preg_match('/^(\d+)/', (string) $minute, $minuteMatch) === 1) {
                            $currentMinute = (int) $minuteMatch[1];
                        } else {
                            return false;
                        }

                        if ($currentMinute < 29) {
                            return false;
                        }
                    }

                    $favoriteSide = $match['bet365_prematch']['favorite_side'] ?? null;
                    $homeScore = (int) ($match['home_score'] ?? 0);
                    $awayScore = (int) ($match['away_score'] ?? 0);

                    if ($favoriteSide === 'home') {
                        return $type === 'fav_losing'
                            ? $homeScore < $awayScore
                            : $homeScore <= $awayScore;
                    }

                    if ($favoriteSide === 'away') {
                        return $type === 'fav_losing'
                            ? $awayScore < $homeScore
                            : $awayScore <= $homeScore;
                    }

                    return false;
                });
                break;

        }

        MarketActivityLiquidity::rememberWaitingFixtures($getData);

        $marketNames = [
            'MATCH_ODDS' => 'match_odds',
            'OVER_UNDER_05' => 'ou_0_5',
            'OVER_UNDER_15' => 'ou_1_5',
            'OVER_UNDER_25' => 'ou_2_5',
            'OVER_UNDER_35' => 'ou_3_5',
            'OVER_UNDER_45' => 'ou_4_5',
            'BOTH_TEAMS_TO_SCORE' => 'btts',
            'CORRECT_SCORE' => 'correct_score',
            'HALF_TIME' => 'first_half',
            'FIRST_HALF_GOALS_05' => 'fh_ou_0_5',
            'FIRST_HALF_GOALS_15' => 'fh_ou_1_5',
        ];
        $marketFilter = request()->input('market_name', 'active');
        $candidates = [];
        $rowCount = 0;
        $liquidityFeedHealth = [];
        foreach ($getData as $key => $match) {
            $status = $match['result_status'] ?? null;
            if ($status === 'Finished' || MatchBackup::isHidden($match, 'football', $now)) {
                continue;
            }
            if (in_array($type, ['prematch_drops', 'market_shock'], true) && $status !== 'Prematch') {
                continue;
            }

            [$marketTypes, $liquidity, $drop, $shockAt] = $match['_market_activity'] ?? prepareMatchOddsMonitoring($match, marketActivitySummary: true);
            if (($type === 'prematch_drops' && ! $drop) || ($type === 'market_shock' && $shockAt < $now - 1200)) {
                continue;
            }
            $markets = [];
            $books = $match['_market_activity_books'] ?? ($index === null ? MarketActivityLiquidity::summaries($match) : null);
            foreach ($marketTypes as $marketKey => $marketType) {
                if ($books !== null && (! isset($books[$marketKey]) || ! MarketActivityLiquidity::visibleSummary($books[$marketKey], $liquidityFeedHealth))) {
                    continue;
                }
                $name = $marketNames[$marketType ?? ''] ?? strtolower((string) ($marketType ?? $marketKey));
                if ($marketFilter === 'active' || $marketFilter === $name) {
                    $markets[$marketKey] = $name;
                }
            }
            if ($markets === []) {
                continue;
            }

            $minutes = (int) ceil(max(0, (int) ($match['timestamp'] ?? $now) - $now) / 60);
            $statusPriority = $status === 'Live' ? 0 : ($minutes <= 5 ? 1 : ($minutes <= 10 ? 2 : 3));
            $priority = $match['_fixture_priority'] ?? $this->footballLeaguePriority((string) ($match['tournament'] ?? ''), $match['tournament_country'] ?? null);
            $candidates[$key] = [$priority, $statusPriority, (float) $liquidity, $minutes, $markets, (int) $match['timestamp']];
            $rowCount += count($markets);
        }
        uasort($candidates, static fn (array $first, array $second): int => ($first[5] <=> $second[5]) ?: ($first[0] <=> $second[0])
            ?: ($first[1] <=> $second[1]) ?: ($second[2] <=> $first[2]));

        $page = max(1, (int) request()->input('page', 1));
        $perPage = min(100, max(1, (int) request()->input('per_page', 20)));
        $offset = ($page - 1) * $perPage;
        $this->marketActivityHasMore = $rowCount > ($offset + $perPage);
        $this->marketActivityNextPage = $this->marketActivityHasMore ? $page + 1 : null;

        $selected = [];
        $remaining = $perPage;
        foreach ($candidates as $key => [$priority, $statusPriority, $liquidity, $minutes, $markets]) {
            $count = count($markets);
            if ($offset >= $count) {
                $offset -= $count;

                continue;
            }
            $selected[$key] = [$statusPriority, $liquidity, $minutes, array_slice($markets, (int) $offset, $remaining, true)];
            $remaining -= count($selected[$key][3]);
            $offset = 0;
            if ($remaining === 0) {
                break;
            }
        }
        if ($selected === []) {
            return [];
        }

        if ($index !== null) {
            $getData = getInRedis('Football:matches', readOnly: true, snapshot: $index, matchKeys: array_keys($selected));
            if ($getData === null || count($getData) !== count($selected)) {
                $attempt = (int) request()->attributes->get('market_activity_index_retry', 0);
                request()->attributes->set('market_activity_index_retry', $attempt + 1);
                if ($attempt >= 1) {
                    request()->attributes->set('market_activity_legacy', true);
                }
                unset($index, $getData, $candidates, $selected);

                return $this->getMarketActivites();
            }
        }
        unset($index, $candidates);

        $mainArray = [];
        foreach ($selected as $key => [$statusPriority, $eventTotalLiquidity, $minutesUntilStart, $selectedMarkets]) {
            $data = $getData[$key];
            $data['markets'] = array_intersect_key($data['markets'], $selectedMarkets);
            $data = prepareMatchOddsMonitoring($data, true);
            $isLive = ($data['result_status'] ?? null) === 'Live';
            $score = $this->getScore($data);
            $displayMinutes = $isLive
                ? $this->calculateMinutes(
                    $data['minutes_status'] ?? $data['result_status'],
                    (int) $data['timestamp'],
                    $data['result_status'],
                    $data['added_time'] ?? [],
                    $data['current_period_start_timestamp'] ?? null
                )
                : null;
            $displayTime = $isLive
                ? (preg_match('/^\d+(?:\+\d*)?$/', (string) $displayMinutes) === 1 ? $displayMinutes."'" : $displayMinutes)
                : MarketActivityTiming::until((int) ($data['timestamp'] ?? 0), $now);

            foreach ($data['markets'] as $marketKey => $markets) {
                if (! is_array($markets)) {
                    continue;
                }

                $runners = [];
                $favoriteIndex = null;
                $lowestBackOdds = null;
                $totalBackSize = 0.0;
                $totalLaySize = 0.0;
                $marketId = null;
                $marketType = null;
                $marketName = null;
                $favoritePreviousBackOdds = null;

                $matchedBook = BetfairMatchedVolume::book(array_filter($markets, 'is_array'));
                foreach ($markets as $market) {
                    if (! is_array($market)) {
                        continue;
                    }

                    $backOdds = (float) ($market['currentBackOdds'] ?? $market['backOdds'] ?? 0);
                    $backSize = (float) ($market['backSize'] ?? 0);
                    $layOdds = (float) ($market['layOdds'] ?? 0);
                    $laySize = (float) ($market['laySize'] ?? 0);

                    $runners[] = [
                        'id' => $market['runnerId'] ?? null,
                        'name' => $market['runner'] ?? '',
                        'matched' => BetfairMatchedVolume::amount($market['matched'] ?? null),
                        'matchedShare' => $matchedBook['shares'][BetfairMatchedVolume::identity($market)] ?? null,
                        'back' => $backOdds,
                        'backSize' => $backSize,
                        'lay' => $layOdds,
                        'laySize' => $laySize,
                        'initialBack' => (float) ($market['initialBackOdds'] ?? 0),
                    ];

                    $runnerIndex = array_key_last($runners);
                    if ($backOdds > 0 && ($lowestBackOdds === null || $backOdds < $lowestBackOdds)) {
                        $lowestBackOdds = $backOdds;
                        $favoriteIndex = $runnerIndex;
                        $favoritePreviousBackOdds = (float) ($market['initialBackOdds'] ?? 0);
                    }

                    $totalBackSize += $backSize;
                    $totalLaySize += $laySize;
                    $marketId ??= $market['marketId'] ?? null;
                    $marketType ??= $market['marketType'] ?? null;
                    $marketName ??= $market['name'] ?? null;
                }

                if (empty($runners)) {
                    continue;
                }

                if ($favoriteIndex === null) {
                    $favoriteIndex = 0;
                    $favoritePreviousBackOdds = (float) ($runners[0]['initialBack'] ?? 0);
                }

                $favoriteBackOdds = (float) $runners[$favoriteIndex]['back'];
                $oddsChangePercent = $favoritePreviousBackOdds > 0
                    ? (($favoritePreviousBackOdds - $favoriteBackOdds) / $favoritePreviousBackOdds) * 100
                    : 0.0;
                $absoluteOddsChange = abs($oddsChangePercent);
                $indicator = $data['market_indicators'][$marketKey] ?? [];
                if (! MarketActivityLiquidity::visible([
                    'runners' => $runners, 'stale' => $indicator['stale'] ?? true,
                    'active' => $indicator['active'] ?? false, 'freshUntil' => $indicator['fresh_until'] ?? null,
                ])) {
                    continue;
                }
                $balance = $indicator['balance'] ?? 'unknown';
                $momentum = $indicator['momentum'] ?? 'unknown';
                $volatility = $absoluteOddsChange >= 10
                    ? 'high'
                    : ($absoluteOddsChange >= 3 ? 'medium' : 'low');
                $pressureDelta = $indicator['delta'] ?? null;
                $delta = $pressureDelta === null ? '—' : ($pressureDelta > 0 ? '+' : '').number_format($pressureDelta, 1).' pp';
                $uiMarket = $selectedMarkets[$marketKey];

                $mainArray[] = [
                    'id' => (int) sprintf('%u', crc32(($data['unique_key'] ?? '').'_'.($marketId ?? $marketKey))),
                    'streamMatchKey' => (string) $key, 'streamMarketKey' => (string) $marketKey,
                    'sport' => 'football',
                    'sportIcon' => '⚽',
                    'status' => $isLive ? 'LIVE' : 'UP',
                    'statusPriority' => $statusPriority,
                    'timestamp' => (int) ($data['timestamp'] ?? 0),
                    'time' => $displayTime,
                    'comp' => $data['tournament'] ?? '',
                    'competition_country' => $data['tournament_country'] ?? null,
                    'match' => ($data['team1'] ?? '').' vs '.($data['team2'] ?? ''),
                    'score' => $score,
                    'market' => $uiMarket,
                    'marketName' => $marketName ?? $marketType ?? $marketKey,
                    'marketDisplayScore' => $uiMarket === 'correct_score' ? $score : null,
                    'matchedTotal' => $matchedBook['total'],
                    'runners' => $runners,
                    'favIdx' => $favoriteIndex,
                    'favorite' => $favoriteIndex !== null ? $runners[$favoriteIndex] : null,
                    'back' => $favoriteBackOdds,
                    'backSize' => $totalBackSize,
                    'lay' => (float) $runners[$favoriteIndex]['lay'],
                    'laySize' => $totalLaySize,
                    'balance' => $balance,
                    'momentum' => $momentum,
                    'delta' => $delta,
                    'volatility' => $volatility,
                    'totalBackSize' => $totalBackSize,
                    'totalLaySize' => $totalLaySize,
                    'backPercent' => $indicator['favorite_back_percent'] ?? null,
                    'layPercent' => $indicator['favorite_lay_percent'] ?? null,
                    'deltaWindows' => $indicator['delta_windows'] ?? [],
                    'lastMarketUpdate' => $indicator['updated_at'] ?? null,
                    'freshUntil' => $indicator['fresh_until'] ?? null,
                    'stale' => $indicator['stale'] ?? true,
                    'marketLiquidity' => $totalBackSize + $totalLaySize,
                    'totalLiquidity' => $eventTotalLiquidity,
                ];
            }
        }

        return $mainArray;
    }
}
