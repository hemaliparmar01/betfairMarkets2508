<?php

namespace App\Traits;

use App\Models\Favorite;
use App\Models\GreyhoundsMatch;
use App\Models\PredictionVote;
use App\Services\MarketActivityLiquidity;
use App\Services\MatchBackup;
use Carbon\Carbon;

trait GreyhoundsTrait
{
    protected bool $greyhoundsHasMore = false;

    protected ?int $greyhoundsNextPage = null;

    protected ?int $greyhoundsNextRefreshAt = null;

    public function getGreyhoundsMatches(bool $grouped = true, bool $prematchOnly = false): array
    {
        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'fav_not_winning'], true)) {
            return [];
        }

        if (in_array(request()->input('type'), ['ht00', '00_70', 'fav_losing', 'prematch_drops', 'market_shock', 'fav_not_winning'], true)) {
            $checkAuthAndSubscription = checkAuthAndSubscription();
            abort_unless($checkAuthAndSubscription['display_odds'], 403, __('An active 7-day free trial or paid subscription is required to use smart filters.'));
        }

        $customerId = request()->user('customers')?->getAuthIdentifier();
        $favorites = $customerId === null ? [] : array_fill_keys(Favorite::query()->where('sport', 'greyhounds')->where('customer_id', $customerId)->pluck('event_key')->all(), true);
        $timezone = getCurrentUserTimezone();
        $today = Carbon::now($timezone)->toDateString();
        $type = request()->input('type', 'all');
        $index = getInRedis('Greyhounds:matches', fixtureIndex: true);
        $raceMetadata = $index === null ? getVisibleSportsMatches('Greyhounds:matches')
            : array_map(static fn (array $race): array => $race + ['markets' => $race['_sort_markets'] ?? []],
                array_filter($index['matches'], static fn (array $race): bool => ! MatchBackup::isHidden($race, 'greyhounds')));

        $matches = array_map(function (array $race): array {
            $race['country'] = $this->getGreyhoundsCountry($race);
            $race['details_available'] = now()->timestamp >= (int) $race['timestamp'] - 300;

            return $race;
        }, $raceMetadata ?? []);
        $boundaries = [];
        foreach ($matches as $race) {
            if (($race['result_status'] ?? '') === 'Finished') {
                continue;
            }
            $boundary = $race['details_available'] ? (int) $race['timestamp'] : (int) $race['timestamp'] - 300;
            if ($boundary > time()) {
                $boundaries[] = $boundary;
            }
        }
        $this->greyhoundsNextRefreshAt = $boundaries === [] ? null : min($boundaries);
        $matches = array_values(array_filter($matches, static function (array $race) use ($today, $timezone, $type, $favorites, $prematchOnly): bool {
            if ($prematchOnly && (($race['result_status'] ?? '') !== 'Prematch' || (int) ($race['timestamp'] ?? 0) <= time())) {
                return false;
            }
            if (! $race['details_available'] || (int) $race['timestamp'] <= time() || ($race['result_status'] ?? '') === 'Finished' || empty($race['betfair_match_id']) || Carbon::createFromTimestamp((int) $race['timestamp'], $timezone)->toDateString() !== $today) {
                return false;
            }

            return match ($type) {
                'live' => false,
                'upcoming' => $race['result_status'] === 'Prematch',
                'finished' => $race['result_status'] === 'Finished',
                'favorites' => isset($favorites[$race['unique_key']]),
                'prematch_drops', 'market_shock' => $race['details_available'] && $race['result_status'] === 'Prematch' && array_any($race['markets'] ?? [], static fn (array $runners): bool => array_any($runners, static fn (array $runner): bool => hasMeaningfulOpeningOdds($runner) && ($type === 'prematch_drops' ? ($runner['prematch_drop_triggered'] ?? false) : (int) ($runner['market_shock_detected_at'] ?? 0) >= time() - 1200))),
                default => true,
            };
        }));
        usort($matches, static fn (array $first, array $second): int => ($type === 'by_time' ? 0 : strcasecmp($first['country'], $second['country']))
            ?: ($first['timestamp'] <=> $second['timestamp'])
            ?: strcmp((string) $first['betfair_match_id'], (string) $second['betfair_match_id']));
        $page = max(1, request()->integer('page', 1));
        $perPage = min(1000, max(1, request()->integer('per_page', 20)));
        if ($prematchOnly) {
            $perPage = min(100, $perPage);
            $selection = MarketActivityLiquidity::paginateMatches($matches, $page, $perPage, true);
            $this->greyhoundsHasMore = $selection['has_more'];
            $this->greyhoundsNextPage = $selection['next_page'];
            $matches = $selection['matches'];
        } else {
            $offset = ($page - 1) * $perPage;
            $this->greyhoundsHasMore = $offset + $perPage < count($matches);
            $this->greyhoundsNextPage = $this->greyhoundsHasMore ? $page + 1 : null;
            $matches = array_slice($matches, $offset, $perPage);
        }
        if ($prematchOnly && $index === null) {
            $matches = array_values(MarketActivityLiquidity::selectedRecords(array_column($matches, null, 'unique_key'), $matches));
        }
        if ($index !== null) {
            $pageMatches = getInRedis('Greyhounds:matches', readOnly: true, matchKeys: array_column($matches, 'unique_key'), snapshot: $index);
            if ($prematchOnly) {
                $pageMatches = MarketActivityLiquidity::selectedRecords($pageMatches ?? [], $matches);
            }
            $matches = array_values(array_filter(array_map(static fn (array $entry): ?array => isset($pageMatches[$entry['unique_key']])
                ? prepareMatchOddsMonitoring(array_replace($pageMatches[$entry['unique_key']], array_intersect_key($entry, ['details_available' => true, 'country' => true])), true) : null, $matches)));
        }
        $ids = array_column($matches, 'betfair_match_id');
        $votes = $ids === [] ? collect() : PredictionVote::query()->where('sport', 'greyhounds')->whereIn('match_id', $ids)->where('poll', 'winner')->select('match_id', 'value')->selectRaw('COUNT(*) as total')->groupBy('match_id', 'value')->get()->groupBy('match_id');
        $customerVotes = $customerId === null || $ids === [] ? [] : PredictionVote::query()->where('sport', 'greyhounds')->where('customer_id', $customerId)->whereIn('match_id', $ids)->where('poll', 'winner')->pluck('value', 'match_id')->all();
        $groups = [];
        $preparedMatches = [];
        foreach ($matches as $match) {
            $match = prepareMatchOddsMonitoring($match, true);
            $match['id'] = (string) $match['betfair_match_id'];
            $match['status'] = $match['result_status'];
            $match['minutes'] = $this->calculateMinutes($match);
            $match['is_favorite'] = isset($favorites[$match['unique_key']]);
            $runners = $match['details_available'] ? array_values($match['markets'][$match['id'].'_WIN'] ?? []) : [];
            usort($runners, static fn (array $a, array $b): int => ($a['sortPriority'] ?? 0) <=> ($b['sortPriority'] ?? 0));
            $match['win_runners'] = $runners;
            $match['indicators'] = $match['details_available'] ? ($match['market_indicators'][$match['id'].'_WIN'] ?? []) : [];
            $match['favorite_runner'] = array_find($runners, static fn (array $runner): bool => (string) $runner['runnerId'] === (string) ($match['indicators']['favorite_id'] ?? ''));
            $match['prediction_counts'] = [];
            foreach ($votes->get($match['id'], collect()) as $vote) {
                $match['prediction_counts'][(string) $vote->value] = (int) $vote->total;
            }
            $sessionKey = "greyhounds_predictions.{$customerId}.{$match['id']}.winner";
            $match['prediction_vote'] = $customerId === null ? null : request()->session()->get($sessionKey, $customerVotes[$match['id']] ?? null);
            if ($match['prediction_vote'] !== null) {
                request()->session()->put($sessionKey, $match['prediction_vote']);
            }
            if (! $match['details_available']) {
                $match['markets'] = [];
                $match['market_indicators'] = [];
                $match['prediction_counts'] = [];
                $match['prediction_vote'] = null;
            }
            $key = $match['country'].'|'.($match['tournament'] ?? '');
            if ($type === 'by_time') {
                $key .= '|'.$match['timestamp'];
            }
            $groups[$key] ??= ['country' => $match['country'], 'tournament_name' => $match['tournament'] ?? '', 'matches' => []];
            $groups[$key]['matches'][] = $match;
            $preparedMatches[] = $match;
        }

        return $grouped ? array_values($groups) : $preparedMatches;
    }

    public function calculateMinutes(array $match): string
    {
        return $match['result_status'] === 'Finished' ? 'Finished' : Carbon::createFromTimestamp((int) $match['timestamp'], getCurrentUserTimezone())->format('H:i');
    }

    private function getGreyhoundsCountry(array $race): string
    {
        $country = $race['country'] ?? null;
        if (is_array($country)) {
            $country = $country['name'] ?? $country['code'] ?? null;
        }

        return is_string($country) && trim($country) !== '' ? trim($country) : __('Other');
    }

    public function getMarketActivites(): array
    {
        return $this->getGreyhoundsMatches(false, prematchOnly: true);
    }

    public function getGreyhoundsMatchDetail(string $matchId): ?array
    {
        // $match = array_find(getVisibleSportsMatches('Greyhounds:matches') ?? [], static fn (array $race): bool => (string) $race['betfair_match_id'] === $matchId);
        $match = array_find(sportsMatchesByBetfairId('Greyhounds:matches', $matchId), static fn (array $candidate): bool => (string) ($candidate['betfair_match_id'] ?? '') === $matchId && ! MatchBackup::isHidden($candidate, 'greyhounds'));
        if ($match === null) {
            $stored = GreyhoundsMatch::query()->with('markets')->where('betfair_match_id', $matchId)->first();
            if ($stored === null) {
                return null;
            }
            $match = $stored->payload;
            $match['markets'] = [];
            foreach ($stored->markets as $runner) {
                $match['markets'][$runner->market_id.'_'.$runner->market_type][] = $runner->payload;
            }
        }
        if (MatchBackup::isHidden($match, 'greyhounds')) {
            return null;
        }
        // $match = prepareMatchOddsMonitoring($match);
        $match['details_available'] = now()->timestamp >= (int) $match['timestamp'] - 300;
        $match['country'] = $this->getGreyhoundsCountry($match);
        $match['id'] = $matchId;
        $match['status'] = $match['result_status'];
        $match['minutes'] = $this->calculateMinutes($match);

        return $match;
    }
}
