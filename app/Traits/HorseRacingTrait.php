<?php

namespace App\Traits;

use App\Models\Favorite;
use App\Models\HorseRacingMatch;
use App\Models\PredictionVote;
use App\Services\BetfairMatchedVolume;
use App\Services\HorseMatchedVolume;
use App\Services\MarketActivityLiquidity;
use App\Services\MatchBackup;
use Carbon\Carbon;

trait HorseRacingTrait
{
    protected bool $horseracingHasMore = false;

    protected ?int $horseracingNextPage = null;

    public function getHorseRacingMatches(bool $grouped = true, bool $prematchOnly = false): array
    {
        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'fav_not_winning'], true)) {
            return [];
        }

        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'prematch_drops', 'market_shock', 'fav_not_winning'], true)) {
            $checkAuthAndSubscription = checkAuthAndSubscription();
            abort_unless($checkAuthAndSubscription['display_odds'], 403, __('An active 7-day free trial or paid subscription is required to use smart filters.'));
        }

        $customerId = request()->user('customers')?->getAuthIdentifier();
        $favorites = $customerId === null ? [] : array_fill_keys(Favorite::query()->where('sport', 'horseracing')->where('customer_id', $customerId)->pluck('event_key')->all(), true);
        $timezone = getCurrentUserTimezone();
        $today = Carbon::now($timezone)->toDateString();
        $type = request()->input('type', 'all');
        $index = getInRedis('HorseRacing:matches', fixtureIndex: true);
        $raceMetadata = $index === null ? getVisibleSportsMatches('HorseRacing:matches')
            : array_map(static fn (array $race): array => $race + ['markets' => $race['_sort_markets'] ?? []],
                array_filter($index['matches'], static fn (array $race): bool => ! MatchBackup::isHidden($race, 'horseracing')));

        $matches = $raceMetadata;
        $matches = array_values(array_filter($matches, static function (array $race) use ($today, $timezone, $type, $favorites, $prematchOnly): bool {
            if ($prematchOnly && (($race['result_status'] ?? '') !== 'Prematch' || (int) ($race['timestamp'] ?? 0) <= time())) {
                return false;
            }
            if (($race['result_status'] ?? '') === 'Finished' || ($race['data_sync_complete'] ?? false) !== true || Carbon::createFromTimestamp((int) $race['timestamp'], $timezone)->toDateString() !== $today) {
                return false;
            }

            return match ($type) {
                'live' => false,
                'upcoming' => $race['result_status'] === 'Prematch',
                'finished' => $race['result_status'] === 'Finished',
                'favorites' => isset($favorites[$race['unique_key']]),
                'prematch_drops', 'market_shock' => $race['result_status'] === 'Prematch' && array_any($race['markets'] ?? [], static fn (array $runners): bool => array_any($runners, static fn (array $runner): bool => hasMeaningfulOpeningOdds($runner) && ($type === 'prematch_drops' ? ($runner['prematch_drop_triggered'] ?? false) : (int) ($runner['market_shock_detected_at'] ?? 0) >= time() - 1200))),
                default => true,
            };
        }));
        if ($type !== 'by_time') {
            $matches = array_map(static fn (array $race): array => prepareMatchOddsMonitoring($race, true), $matches);
        }
        usort($matches, static function (array $first, array $second) use ($type): int {
            if ($type === 'by_time') {
                return $first['timestamp'] <=> $second['timestamp'];
            }
            $bucket = static fn (array $race): int => $race['result_status'] === 'Finished' ? 4 : ($race['timestamp'] - time() <= 300 ? 1 : ($race['timestamp'] - time() <= 600 ? 2 : 3));
            $strength = ['strong_back' => 0, 'strong_lay' => 0, 'back' => 1, 'lay' => 1, 'neutral' => 2];
            $left = $first['market_indicators'][$first['betfair_match_id'].'_WIN'] ?? [];
            $right = $second['market_indicators'][$second['betfair_match_id'].'_WIN'] ?? [];

            return ($bucket($first) <=> $bucket($second))
                ?: (($strength[$left['momentum'] ?? 'neutral'] ?? $strength['neutral']) <=> ($strength[$right['momentum'] ?? 'neutral'] ?? $strength['neutral']))
                ?: (($right['liquidity'] ?? 0) <=> ($left['liquidity'] ?? 0))
                ?: ($first['timestamp'] <=> $second['timestamp']);
        });
        $page = max(1, request()->integer('page', 1));
        $perPage = min(1000, max(1, request()->integer('per_page', 20)));
        if ($prematchOnly) {
            $perPage = min(100, $perPage);
            $selection = MarketActivityLiquidity::paginateMatches($matches, $page, $perPage, true);
            $this->horseracingHasMore = $selection['has_more'];
            $this->horseracingNextPage = $selection['next_page'];
            $matches = $selection['matches'];
        } else {
            $offset = ($page - 1) * $perPage;
            $this->horseracingHasMore = $offset + $perPage < count($matches);
            $this->horseracingNextPage = $this->horseracingHasMore ? $page + 1 : null;
            $matches = array_slice($matches, $offset, $perPage);
        }
        if ($prematchOnly && $index === null) {
            $matches = array_values(MarketActivityLiquidity::selectedRecords(array_column($matches, null, 'unique_key'), $matches));
        }
        if ($index !== null) {
            $pageMatches = getInRedis('HorseRacing:matches', readOnly: true, matchKeys: array_column($matches, 'unique_key'), snapshot: $index);
            if ($prematchOnly) {
                $pageMatches = MarketActivityLiquidity::selectedRecords($pageMatches ?? [], $matches);
            }
            $matches = array_values(array_filter(array_map(static fn (array $entry): ?array => isset($pageMatches[$entry['unique_key']])
                ? prepareMatchOddsMonitoring(array_replace($pageMatches[$entry['unique_key']], array_intersect_key($entry, ['details_available' => true, 'country' => true])), true) : null, $matches)));
        }
        $ids = array_column($matches, 'betfair_match_id');
        $votes = $ids === [] ? collect() : PredictionVote::query()->where('sport', 'horseracing')->whereIn('match_id', $ids)->where('poll', 'winner')->select('match_id', 'value')->selectRaw('COUNT(*) as total')->groupBy('match_id', 'value')->get()->groupBy('match_id');
        $customerVotes = $customerId === null || $ids === [] ? [] : PredictionVote::query()->where('sport', 'horseracing')->where('customer_id', $customerId)->whereIn('match_id', $ids)->where('poll', 'winner')->pluck('value', 'match_id')->all();
        $groups = [];
        $preparedMatches = [];
        foreach ($matches as $match) {
            if ($type === 'by_time') {
                $match = prepareMatchOddsMonitoring($match, true);
            }
            $match['id'] = (string) $match['betfair_match_id'];
            $match['status'] = $match['result_status'];
            $match['minutes'] = $this->calculateMinutes($match);
            $match['is_favorite'] = isset($favorites[$match['unique_key']]);
            $runners = array_values($match['markets'][$match['id'].'_WIN'] ?? []);
            usort($runners, static fn (array $a, array $b): int => ($a['sortPriority'] ?? 0) <=> ($b['sortPriority'] ?? 0));
            $matched = HorseMatchedVolume::summaries($runners, $match['_matched_volume_history'][$match['id'].'_WIN'] ?? [], microtime(true), racingFeedHealth('horse_prematch'));
            foreach ($runners as &$runner) {
                $runner['matched_volume'] = $matched[BetfairMatchedVolume::identity($runner)];
            }
            unset($runner);
            $match['win_runners'] = $runners;
            $match['indicators'] = $match['market_indicators'][$match['id'].'_WIN'] ?? [];
            $match['favorite_runner'] = array_find($runners, static fn (array $runner): bool => (string) $runner['runnerId'] === (string) ($match['indicators']['favorite_id'] ?? ''));
            $match['prediction_counts'] = [];
            foreach ($votes->get($match['id'], collect()) as $vote) {
                $match['prediction_counts'][(string) $vote->value] = (int) $vote->total;
            }
            $sessionKey = "horseracing_predictions.{$customerId}.{$match['id']}.winner";
            $match['prediction_vote'] = $customerId === null ? null : request()->session()->get($sessionKey, $customerVotes[$match['id']] ?? null);
            if ($match['prediction_vote'] !== null) {
                request()->session()->put($sessionKey, $match['prediction_vote']);
            }
            $key = ($match['country'] ?? '').'|'.$match['tournament'].'|'.$match['status'];
            if ($type === 'by_time') {
                $key .= '|'.$match['timestamp'];
            }
            $groups[$key] ??= ['tournament_name' => $match['tournament'], 'tournament_country' => $match['country'] ?? null, 'status' => $match['status'], 'matches' => []];
            $groups[$key]['matches'][] = $match;
            $preparedMatches[] = $match;
        }

        return $grouped ? array_values($groups) : $preparedMatches;
    }

    public function calculateMinutes(array $match): string
    {
        return $match['result_status'] === 'Finished' ? 'Finished' : Carbon::createFromTimestamp((int) $match['timestamp'], getCurrentUserTimezone())->format('H:i');
    }

    public function getMarketActivites(): array
    {
        return $this->getHorseRacingMatches(false, prematchOnly: true);
    }

    public function getHorseRacingMatchDetail(string $matchId): ?array
    {
        // $match = array_find(getVisibleSportsMatches('HorseRacing:matches') ?? [], static fn (array $race): bool => (string) $race['betfair_match_id'] === $matchId);
        $match = array_find(sportsMatchesByBetfairId('HorseRacing:matches', $matchId), static fn (array $candidate): bool => (string) ($candidate['betfair_match_id'] ?? '') === $matchId && ! MatchBackup::isHidden($candidate, 'horseracing'));
        if ($match === null) {
            $stored = HorseRacingMatch::query()->with('markets')->where('betfair_match_id', $matchId)->first();
            if ($stored === null) {
                return null;
            }
            $match = $stored->payload;
            $match['markets'] = [];
            foreach ($stored->markets as $runner) {
                $match['markets'][$runner->market_id.'_'.$runner->market_type][] = $runner->payload;
            }
        }
        if (MatchBackup::isHidden($match, 'horseracing')) {
            return null;
        }
        // $match = prepareMatchOddsMonitoring($match);
        $match['id'] = $matchId;
        $match['status'] = $match['result_status'];
        $match['minutes'] = $this->calculateMinutes($match);

        return $match;
    }
}
