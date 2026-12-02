<?php

namespace App\Services;

use App\Http\Controllers\Users\Football\FootballSyncController;

class FootballMatchCache extends MatchRecordCache
{
    public static function allowsMarketData(array $match): bool
    {
        return ! empty($match['betfair_match_id']) || FootballSyncController::allowsFootballCompetition($match);
    }

    protected function allowed(array $match): bool
    {
        return self::allowsMarketData($match);
    }

    /** @param array<string, mixed> $match
     * @return array<string, mixed>
     */
    protected function entry(string $key, array $match, string $encoded, int $expires): array
    {
        $entry = parent::entry($key, $match, $encoded, $expires);
        $entry['_market_activity_books'] = MarketActivityLiquidity::summaries($match);

        return $entry;
    }
}
