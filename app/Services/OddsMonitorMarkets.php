<?php

namespace App\Services;

class OddsMonitorMarkets
{
    public const SPORTS = [
        'football' => ['Football', 'football', 'soccer'],
        'tennis' => ['Tennis', 'tennis', 'tennis'],
        'basketball' => ['Basketball', 'basketball', 'basketball'],
        'cricket' => ['Cricket', 'cricket', 'cricket'],
        'icehockey' => ['IceHockey', 'ice_hockey', 'ice-hockey'],
        'americanfootball' => ['AmericanFootball', 'american_football', 'american-football'],
        'baseball' => ['Baseball', 'baseball', 'baseball'],
    ];

    public static function type(string $market): string
    {
        return match ($market) {
            'match' => 'MATCH_ODDS', 'first-match' => 'HALF_TIME', 'btts' => 'BOTH_TEAMS_TO_SCORE',
            'first-0.5' => 'FIRST_HALF_GOALS_05', 'first-1.5' => 'FIRST_HALF_GOALS_15',
            default => 'OVER_UNDER_'.(int) round((float) $market * 10),
        };
    }

    /** @return list<string> */
    public static function sides(string $market, string $sport): array
    {
        if (in_array($market, ['match', 'first-match'], true)) {
            return in_array($sport, ['football', 'icehockey', 'cricket'], true) ? ['home', 'draw', 'away'] : ['home', 'away'];
        }

        return $market === 'btts' ? ['yes', 'no'] : ['over', 'under'];
    }

    public static function matches(array $runner, string $market, string $sport): bool
    {
        $type = $runner['marketType'] ?? '';
        if ($sport === 'football') {
            return BetfairFootballTotals::matches($runner, self::type($market));
        }
        if ($market === 'match') {
            return $sport === 'icehockey' ? $type === 'MATCH_ODDS' || $type === 'RT_MATCH_ODDS' : in_array($type, ['MATCH_ODDS', 'MONEY_LINE'], true);
        }
        if (str_starts_with($market, 'first-')) {
            return $type === self::type($market);
        }
        if ($market === 'btts') {
            return $type === 'BOTH_TEAMS_TO_SCORE';
        }
        if (BetfairFootballTotals::matches($runner, self::type($market))) {
            return true;
        }
        if ($type !== 'COMBINED_TOTAL') {
            return false;
        }
        $name = trim((string) ($runner['runner'] ?? ''));
        $line = preg_match('/^(?:over|under)\s+\+?(\d+(?:\.\d+)?)/i', $name, $parts) ? $parts[1] : ($runner['handicap'] ?? null);

        return is_numeric($line) && abs((float) $line - (float) $market) < 0.000001;
    }
}
