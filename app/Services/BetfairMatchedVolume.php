<?php

namespace App\Services;

class BetfairMatchedVolume
{
    public static function amount(mixed $value): ?float
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0 ? (float) $value : null;
    }

    public static function identity(array $runner): string
    {
        return json_encode([(string) ($runner['marketId'] ?? ''), (string) ($runner['runnerId'] ?? ''), (float) ($runner['handicap'] ?? 0)]);
    }

    /** Only a complete single market can provide the denominator for outcome shares. */
    public static function book(array $runners): array
    {
        $amounts = [];
        $marketIds = [];
        $complete = $runners !== [];
        foreach ($runners as $runner) {
            $id = self::identity($runner);
            $amount = self::amount($runner['matched'] ?? null);
            $marketIds[(string) ($runner['marketId'] ?? '')] = true;
            if (! isset($runner['marketId'], $runner['runnerId']) || (string) $runner['marketId'] === '' || (string) $runner['runnerId'] === '' || $amount === null || (array_key_exists($id, $amounts) && $amounts[$id] !== $amount)) {
                $complete = false;
            }
            $amounts[$id] = $amount;
        }
        $total = $complete && count($marketIds) === 1 ? array_sum($amounts) : null;
        if ($total !== null && ! is_finite($total)) {
            $total = null;
        }
        $shares = [];
        foreach ($amounts as $id => $amount) {
            $shares[$id] = $total > 0 && $amount !== null ? 100 * $amount / $total : null;
        }

        return ['total' => $total, 'amounts' => $amounts, 'shares' => $shares, 'currency' => 'GBP'];
    }
}
