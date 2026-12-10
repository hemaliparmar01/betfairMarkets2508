<?php

namespace App\Services;

class OddsMonitorBaseline
{
    /**
     * Offered Back/Lay sizes are not matched volume. Only an observed quote with
     * positive runner matched volume can establish this monitor's baseline.
     *
     * @param  array<string, mixed>  $quote
     * @param  array<string, mixed>  $previous
     * @return array<string, mixed>|null
     */
    public static function capture(array $quote, array $previous, float $observedAt, bool $canStart = true): ?array
    {
        $baseline = $previous['monitor_matched_baseline'] ?? null;
        if (self::valid($baseline)) {
            return $baseline;
        }
        $price = $quote['backOdds'] ?? null;
        $matched = $quote['matched'] ?? null;
        if (! $canStart || ! self::positive($price, 1) || ! self::positive($matched, 0)) {
            return null;
        }

        return ['version' => 1, 'odds' => (float) $price, 'matched' => (float) $matched, 'observed_at' => $observedAt];
    }

    public static function valid(mixed $baseline): bool
    {
        return is_array($baseline) && ($baseline['version'] ?? null) === 1
            && self::positive($baseline['odds'] ?? null, 1)
            && self::positive($baseline['matched'] ?? null, 0)
            && self::positive($baseline['observed_at'] ?? null, 0);
    }

    private static function positive(mixed $value, float $minimum): bool
    {
        return is_numeric($value) && is_finite((float) $value) && (float) $value > $minimum;
    }
}
