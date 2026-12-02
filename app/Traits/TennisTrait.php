<?php

namespace App\Traits;

use App\Http\Controllers\Users\Tennis\TennisSyncController;
use App\Models\Favorite;
use App\Models\PredictionVote;
use App\Models\TennisMatch;
use App\Services\MarketActivityLiquidity;
use App\Services\MarketActivityTiming;
use App\Services\MatchBackup;
use Carbon\Carbon;

trait TennisTrait
{
    protected bool $tennisHasMore = false;

    protected ?int $tennisNextPage = null;

    protected bool $marketActivityHasMore = false;

    protected ?int $marketActivityNextPage = null;

    protected static function tennisFixtureId(array $match): ?string
    {
        if (filled($match['sportsApiPro_match_id'] ?? null)) {
            return (string) $match['sportsApiPro_match_id'];
        }

        return filled($match['betfair_match_id'] ?? null) ? 'betfair:'.$match['betfair_match_id'] : null;
    }

    public function getTennisMatches(?array &$matchesById = null, bool $prematchOnly = false): array
    {
        if (in_array(request()->input('type'), ['ht00', '00_70'], true)) {
            return [];
        }

        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'prematch_drops', 'market_shock', 'fav_not_winning'], true)) {
            $checkAuthAndSubscription = checkAuthAndSubscription();
            abort_unless($checkAuthAndSubscription['display_odds'], 403, __('An active 7-day free trial or paid subscription is required to use smart filters.'));
        }

        $type = request()->input('type', 'all');
        $index = getInRedis('Tennis:matches', fixtureIndex: true);
        $visibleMatches = array_filter($index['matches'] ?? getVisibleSportsMatches('Tennis:matches'), static fn (array $match): bool => ($prematchOnly || TennisSyncController::tennisCompetition($match) !== null) && ! MatchBackup::isHidden($match, 'tennis'));

        $customerId = request()->user('customers')?->getAuthIdentifier();
        $favoriteKeys = $customerId === null ? [] : array_fill_keys(Favorite::query()->where('sport', 'tennis')->where('customer_id', $customerId)->pluck('event_key')->all(), true);
        $timezone = getCurrentUserTimezone();
        $today = Carbon::now($timezone)->toDateString();
        $matches = array_filter($visibleMatches, static function (array $match) use ($today, $timezone, $type, $favoriteKeys, $index, $prematchOnly): bool {
            if ($prematchOnly && (($match['result_status'] ?? '') !== 'Prematch'
                || ! MarketActivityTiming::matchesStartWindow((int) ($match['timestamp'] ?? 0)))) {
                return false;
            }

            if (! isset($match['timestamp']) || (! filled($match['sportsApiPro_match_id'] ?? null) && ! ($prematchOnly && filled($match['betfair_match_id'] ?? null)))) {
                return false;
            }
            $status = $match['result_status'] ?? 'Prematch';
            if (! $prematchOnly && $status === 'Prematch' && Carbon::createFromTimestamp((int) $match['timestamp'], $timezone)->toDateString() !== $today) {
                return false;
            }

            return match ($type) {
                'live' => $status === 'Live',
                'upcoming' => $status === 'Prematch',
                'finished' => $status === 'Finished' && (int) $match['timestamp'] >= time() - 30 * 86400,
                'favorites' => isset($favoriteKeys[$match['unique_key'] ?? '']),
                'fav_losing', 'fav_not_winning' => $status === 'Live'
                    && (float) ($match['prematch_favorite_odds'] ?? 0) >= 1.01
                    && (float) ($match['prematch_favorite_odds'] ?? 0) <= ($type === 'fav_losing' ? 2.10 : 1.87)
                    && ($type !== 'fav_not_winning' || (int) ($match['current_set'] ?? 1) >= 2)
                    && isset($match['home_score'], $match['away_score'])
                    && match ($match['prematch_favorite_side'] ?? null) {
                        'home' => $type === 'fav_losing' ? [$match['home_score'], $match['home_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] < [$match['away_score'], $match['away_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] : [$match['home_score'], $match['home_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] <= [$match['away_score'], $match['away_score_data']['period'.($match['current_set'] ?? 1)] ?? 0],
                        'away' => $type === 'fav_losing' ? [$match['away_score'], $match['away_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] < [$match['home_score'], $match['home_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] : [$match['away_score'], $match['away_score_data']['period'.($match['current_set'] ?? 1)] ?? 0] <= [$match['home_score'], $match['home_score_data']['period'.($match['current_set'] ?? 1)] ?? 0],
                        default => false,
                    },
                'prematch_drops', 'market_shock' => $status === 'Prematch' && ($index !== null ? ($type === 'prematch_drops' ? ($match['_market_activity'][2] ?? false) : (int) ($match['_market_activity'][3] ?? 0) >= time() - 1200) : array_any($match['markets'] ?? [], static fn (array $runners): bool => array_any($runners, static fn (array $runner): bool => hasMeaningfulOpeningOdds($runner) && ($type === 'prematch_drops' ? ($runner['prematch_drop_triggered'] ?? false) === true : (int) ($runner['market_shock_detected_at'] ?? 0) >= time() - 1200)))),
                default => true,
            };
        });
        usort($matches, static function (array $left, array $right) use ($type, $prematchOnly): int {
            if ($prematchOnly || $type === 'by_time') {
                return (int) $left['timestamp'] <=> (int) $right['timestamp'];
            }
            $priority = ($left['_fixture_priority'] ?? TennisSyncController::tennisCompetitionPriority($left)) <=> ($right['_fixture_priority'] ?? TennisSyncController::tennisCompetitionPriority($right));
            if ($priority !== 0) {
                return $priority;
            }
            $order = ['Live' => 0, 'Prematch' => 1, 'Finished' => 2];

            return (($order[$left['result_status']] ?? 3) <=> ($order[$right['result_status']] ?? 3)) ?: ((int) $left['timestamp'] <=> (int) $right['timestamp']);
        });
        $page = max(1, (int) request()->input('page', 1));
        $perPage = min(1000, max(1, (int) request()->input('per_page', 20)));
        if ($prematchOnly) {
            $perPage = min(100, $perPage);
            $selection = MarketActivityLiquidity::paginateMatches($matches, $page, $perPage, false);
            $this->tennisHasMore = $selection['has_more'];
            $this->tennisNextPage = $selection['next_page'];
            $matches = $selection['matches'];
        } else {
            $offset = ($page - 1) * $perPage;
            $this->tennisHasMore = $offset + $perPage < count($matches);
            $this->tennisNextPage = $this->tennisHasMore ? $page + 1 : null;
            $matches = array_slice($matches, $offset, $perPage);
        }
        $pageMatches = $index === null ? $visibleMatches : getInRedis(
            'Tennis:matches', readOnly: true, matchKeys: array_column($matches, 'unique_key'), snapshot: $index,
        );
        if ($prematchOnly) {
            $pageMatches = MarketActivityLiquidity::selectedRecords($pageMatches ?? [], $matches);
            $matches = array_values($pageMatches);
        }
        if ($index !== null) {
            $matches = array_values(array_filter(array_map(static fn (array $entry): ?array => $pageMatches[$entry['unique_key']] ?? null, $matches)));
        }
        if ($matchesById !== null) {
            $matchesById = array_intersect_key($pageMatches, array_fill_keys(array_column($matches, 'unique_key'), true));
        }
        unset($visibleMatches);
        $matchIds = array_map(static fn (array $match): string => self::tennisFixtureId($match), $matches);
        $votes = $matchIds === [] ? collect() : PredictionVote::query()->where('sport', 'tennis')->whereIn('match_id', $matchIds)->where('poll', '1x2')->select('match_id', 'value')->selectRaw('COUNT(*) as total')->groupBy('match_id', 'value')->get()->groupBy('match_id');
        $customerVotes = $customerId === null || $matchIds === [] ? [] : PredictionVote::query()->where('sport', 'tennis')->where('customer_id', $customerId)->whereIn('match_id', $matchIds)->where('poll', '1x2')->pluck('value', 'match_id')->all();
        $groups = [];
        $marketType = request()->input('market_name', 'MATCH_ODDS');
        foreach ($matches as $match) {
            if (! isset($matchesById[$match['unique_key'] ?? ''])) {
                $match = prepareMatchOddsMonitoring($match);
            }
            $runners = [];
            foreach ($match['markets'] ?? [] as $marketRunners) {
                if (($marketRunners[array_key_first($marketRunners)]['marketType'] ?? null) === $marketType) {
                    $runners = array_values($marketRunners);
                    break;
                }
            }
            usort($runners, static function (array $first, array $second) use ($match, $marketType): int {
                if ($marketType !== 'MATCH_ODDS') {
                    return (int) ($first['sortPriority'] ?? 0) <=> (int) ($second['sortPriority'] ?? 0);
                }
                $team1 = strtolower((string) $match['team1']);
                $rank = static fn (array $runner): int => in_array(strtolower($runner['runner'] ?? ''), ['draw', 'the draw', 'tie'], true) ? 1 : (strtolower($runner['runner'] ?? '') === $team1 ? 0 : 2);

                return $rank($first) <=> $rank($second);
            });
            foreach ($runners as &$runner) {
                $initial = (float) ($runner['initialBackOdds'] ?? 0);
                $current = (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0);
                $runner['odds_direction'] = $initial > 0 && $current > 0 ? ($current < $initial ? 'down' : ($current > $initial ? 'up' : 'same')) : 'same';
            }
            unset($runner);
            $matchId = self::tennisFixtureId($match);
            $predictionCounts = ['1' => 0, '2' => 0, 'X' => 0];
            foreach ($votes->get($matchId, collect()) as $vote) {
                $predictionCounts[$vote->value] = (int) $vote->total;
            }
            $sessionKey = "tennis_predictions.{$customerId}.{$matchId}.1x2";
            $customerVote = $customerId === null ? null : request()->session()->get($sessionKey, $customerVotes[$matchId] ?? null);
            if ($customerId !== null && $customerVote !== null) {
                request()->session()->put($sessionKey, $customerVote);
            }
            $groupKey = ($match['tournament_country'] ?? '').'|'.($match['tournament'] ?? 'Tennis').'|'.$match['result_status'];
            if ($type === 'by_time' || $prematchOnly) {
                $groupKey .= '|'.$match['timestamp'];
            }
            $groups[$groupKey] ??= ['tournament_name' => $match['tournament'] ?? 'Tennis', 'tournament_logo' => $match['tournament_logo'] ?? null, 'tournament_country' => $match['tournament_country'] ?? null, 'status' => $match['result_status'], 'matches' => []];
            $groups[$groupKey]['matches'][] = array_replace($match, [
                'fixture_id' => $matchId,
                'status' => $match['result_status'],
                'is_favorite' => isset($favoriteKeys[$match['unique_key']]),
                'score' => $this->getScore($match),
                'home_score_display' => $this->formatTennisScore($match['home_score_data'] ?? []),
                'away_score_display' => $this->formatTennisScore($match['away_score_data'] ?? []),
                'minutes' => $this->calculateMinutes($match),
                'markets' => $runners,
                'prediction_has_draw' => array_any($match['markets'] ?? [], static fn (array $selections): bool => array_any($selections, static fn (array $runner): bool => ($runner['marketType'] ?? '') === 'MATCH_ODDS' && in_array(strtolower($runner['runner'] ?? ''), ['draw', 'the draw', 'tie'], true))),
                'prediction_counts' => $predictionCounts,
                'prediction_vote' => $customerVote,
            ]);
        }

        return array_values($groups);
    }

    public function formatTennisScore(array $score): string
    {
        return isset($score['current']) ? (string) $score['current'] : (isset($score['display']) ? (string) $score['display'] : '—');
    }

    public function getScore(array $match): string
    {
        if (($match['result_status'] ?? 'Prematch') === 'Prematch') {
            return '—';
        }
        $home = $match['home_score_data'] ?? [];
        $away = $match['away_score_data'] ?? [];
        $home['current'] ??= $home['display'] ?? $match['home_score'] ?? null;
        $away['current'] ??= $away['display'] ?? $match['away_score'] ?? null;

        return $this->formatTennisScore($home).' - '.$this->formatTennisScore($away);
    }

    public function calculateMinutes(array $match): string
    {
        $status = $match['result_status'] ?? 'Prematch';
        $phase = $match['minutes_status'] ?? $status;
        if (in_array($phase, ['Postponed', 'Cancelled', 'Delayed', 'Retired', 'Walkover'], true)) {
            return $phase;
        }
        if ($status === 'Prematch') {
            $currentTimezone = getCurrentUserTimezone();
            if (Carbon::now($currentTimezone)->format('Y-m-d') == Carbon::parse($match['timestamp'])->timezone($currentTimezone)->format('Y-m-d')) {
                $time = Carbon::createFromTimestamp((int) $match['timestamp'], $currentTimezone)->format('H:i');
            } else {
                $time = Carbon::parse($match['timestamp'])->timezone($currentTimezone)->format('d M H:i');
            }

            return $time;
        }
        if ($status === 'Finished') {
            return 'FT';
        }

        return $phase;
    }

    public function getAllMarkets(): array
    {
        return ['default' => 'MATCH_ODDS', 'options' => [
            ['value' => 'MATCH_ODDS', 'label' => 'Match Winner (2-Way)', 'oddsCount' => 2],
            ['value' => 'NUMBER_OF_SETS', 'label' => 'Total Sets', 'oddsCount' => 2],
        ]];
    }

    public function getTennisMatchDetail(string $matchId): ?array
    {
        $betfairId = str_starts_with($matchId, 'betfair:') ? substr($matchId, 8) : null;
        if (! ctype_digit($betfairId ?? $matchId)) {
            return null;
        }
        $candidates = $betfairId === null ? getInRedis('Tennis:matches', matchIds: [$matchId]) : sportsMatchesByBetfairId('Tennis:matches', $betfairId);
        $match = array_find($candidates ?? [], static fn (array $candidate): bool => self::tennisFixtureId($candidate) === $matchId && ! MatchBackup::isHidden($candidate, 'tennis'));
        if ($match === null) {
            $stored = TennisMatch::query()->with('markets')
                ->where($betfairId === null ? 'sports_api_pro_match_id' : 'betfair_match_id', $betfairId ?? $matchId)
                ->first();
            if ($stored === null) {
                return null;
            }
            $match = array_replace($stored->payload ?? [], ['unique_key' => $stored->unique_key, 'team1' => $stored->team1, 'team2' => $stored->team2, 'tournament' => $stored->tournament, 'result_status' => $stored->result_status, 'minutes_status' => $stored->minutes_status, 'timestamp' => $stored->start_timestamp, 'markets' => []]);
            foreach ($stored->markets->sortBy('sort_priority') as $market) {
                $match['markets'][$market->market_id.'_'.$market->market_type][] = $market->payload;
            }
            foreach (['home_team_logo' => 'home_team_id', 'away_team_logo' => 'away_team_id'] as $logo => $idKey) {
                $id = (int) ($match[$idKey] ?? 0);
                $images = $id > 0 ? glob(public_path("images/tennis/teams/{$id}.*")) : [];
                $match[$logo] = $images && is_file($images[0]) ? '/images/tennis/teams/'.basename($images[0]) : null;
            }
        }
        if (TennisSyncController::tennisCompetition($match) === null || MatchBackup::isHidden($match, 'tennis')) {
            return null;
        }
        // $match = prepareMatchOddsMonitoring($match);
        $markets = [];
        foreach ($match['markets'] ?? [] as $marketRunners) {
            if (! is_array($marketRunners)) {
                continue;
            }
            // $runners = array_values($marketRunners);
            // usort($runners, static fn (array $left, array $right): int => (int) ($left['sortPriority'] ?? 0) <=> (int) ($right['sortPriority'] ?? 0));
            foreach ($marketRunners as $runner) {
                $marketType = $runner['marketType'] ?? '';
                $current = (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0);
                // if ($current <= 0) {
                //     continue;
                // }
                $initial = (float) ($runner['initialBackOdds'] ?? 0);
                // $history = array_values(array_filter($runner['backOddsHistory'] ?? [], static fn (array $point): bool => (float) ($point['odds'] ?? 0) > 0));
                $markets[$marketType] ??= ['type' => $marketType, 'label' => $runner['name'] ?? 'Market', 'runners' => []];
                $markets[$marketType]['runners'][] = [
                    'runner_id' => $runner['runnerId'] ?? null,
                    'match_id' => $matchId,
                    'market_id' => $runner['marketId'] ?? null,
                    'history' => oddsMovementHistory($runner),
                    'history_incomplete' => (bool) ($runner['odds_history_incomplete'] ?? false),
                    'name' => $runner['runner'] ?? 'Selection',
                    'initial_back_odds' => $initial,
                    'current_back_odds' => $current,
                    'direction' => $initial > 1 ? $current <=> $initial : 0,
                    'change_percent' => $initial > 0 ? (($current - $initial) / $initial) * 100 : 0,
                    // 'history' => count($history) > 12 ? array_merge([$history[0]], array_slice($history, -11)) : $history,
                ];
            }
        }
        // usort($markets, static fn (array $left, array $right): int => (($left['type'] !== 'MATCH_ODDS') <=> ($right['type'] !== 'MATCH_ODDS')) ?: ($left['label'] <=> $right['label']));

        return array_replace($match, ['home_score_display' => $this->formatTennisScore($match['home_score_data'] ?? []), 'away_score_display' => $this->formatTennisScore($match['away_score_data'] ?? []), 'id' => $matchId, 'status' => $match['result_status'], 'score' => $this->getScore($match), 'minutes' => $this->calculateMinutes($match), 'markets' => $markets]);
    }

    public function getMarketActivites(): array
    {
        $matchesById = [];
        $groups = $this->getTennisMatches($matchesById, prematchOnly: true);
        $this->marketActivityHasMore = $this->tennisHasMore;
        $this->marketActivityNextPage = $this->tennisNextPage;
        $marketType = request()->filled('market_name') && request()->input('market_name') !== 'active' ? request()->input('market_name') : null;
        $filter = request()->input('type');
        $rows = [];
        foreach ($groups as $group) {
            foreach ($group['matches'] as $match) {
                $raw = $matchesById[$match['unique_key']] ?? $match;
                if ($marketType !== null) {
                    $raw['markets'] = array_filter($raw['markets'] ?? [], static fn (array $runners): bool => ($runners[array_key_first($runners)]['marketType'] ?? '') === $marketType);
                }
                $raw = prepareMatchOddsMonitoring($raw, true);
                foreach ($raw['markets'] ?? [] as $key => $runners) {
                    $favorite = null;
                    foreach ($runners as $runner) {
                        $back = (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0);
                        if ($back > 0 && ($favorite === null || $back < (float) ($favorite['currentBackOdds'] ?? $favorite['backOdds'] ?? 0))) {
                            $favorite = $runner;
                        }
                    }
                    if (in_array($filter, ['prematch_drops', 'market_shock'], true) && ! array_any($runners, static fn (array $runner): bool => $filter === 'prematch_drops' ? ($runner['prematch_drop_triggered'] ?? false) === true : (int) ($runner['market_shock_detected_at'] ?? 0) >= time() - 1200)) {
                        continue;
                    }
                    $first = $runners[array_key_first($runners)] ?? [];
                    $rows[] = ['streamMatchKey' => (string) $match['unique_key'], 'streamMarketKey' => (string) $key, 'timestamp' => $match['timestamp'] ?? null, 'id' => $key, 'match_id' => self::tennisFixtureId($match), 'team1' => $match['team1'], 'team2' => $match['team2'], 'tournament' => $group['tournament_name'], 'status' => $match['status'], 'minutes' => $match['minutes'], 'score' => $match['score'], 'marketName' => $first['name'] ?? $first['marketType'] ?? 'Market', 'marketType' => $first['marketType'] ?? '', 'runners' => array_values($runners), 'favorite' => $favorite, 'indicators' => $raw['market_indicators'][$key] ?? []];
                }
            }
        }

        return $rows;
    }
}
