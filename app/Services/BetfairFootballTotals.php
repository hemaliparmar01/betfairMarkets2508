<?php

namespace App\Services;

final class BetfairFootballTotals
{
    /** @param array<string, mixed> $runner */
    public static function matches(array $runner, string $marketType): bool
    {
        if (($runner['marketType'] ?? '') === $marketType) {
            return true;
        }
        if (($runner['marketType'] ?? '') !== 'ALT_TOTAL_GOALS' || ! preg_match('/^OVER_UNDER_(\d+)$/D', $marketType, $target)) {
            return false;
        }
        $name = trim((string) ($runner['runner'] ?? ''));
        if (preg_match('/^(?:over|under)\s+\+?(\d+(?:\.\d+)?)\s*(?:goals?)?$/iD', $name, $selection)) {
            $line = (float) $selection[1];
        } elseif (preg_match('/^(?:over|under)$/iD', $name) && is_numeric($runner['handicap'] ?? null)) {
            $line = (float) $runner['handicap'];
        } else {
            return false;
        }

        return is_finite($line) && abs($line - (int) $target[1] / 10) < 0.000001;
    }

    /** @param list<array<string, mixed>> $runners
     * @return list<array<string, mixed>>
     */
    public static function preferDedicated(array $runners, string $marketType): array
    {
        if (! str_starts_with($marketType, 'OVER_UNDER_') || array_filter($runners, static fn (array $runner): bool => ($runner['marketType'] ?? '') === 'ALT_TOTAL_GOALS') === []) {
            return $runners;
        }
        $priced = array_values(array_filter($runners, static fn (array $runner): bool => (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0) > 1));
        $native = array_values(array_filter($priced, static fn (array $runner): bool => ($runner['marketType'] ?? '') === $marketType
            && (float) ($runner['currentBackOdds'] ?? $runner['backOdds'] ?? 0) > 1));

        return $native !== [] ? $native : ($priced !== [] ? $priced : $runners);
    }
}
