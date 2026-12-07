<?php

namespace App\Services;

final class BetfairFeedSession
{
    /**
     * serialize_precision=14 rounds current epoch timestamps to 100 microseconds.
     * Accept that serialization noise, far below the receiver reconnect backoff.
     */
    public static function matches(mixed $first, mixed $second): bool
    {
        if (! is_numeric($first) || ! is_numeric($second)) {
            return false;
        }
        $first = (float) $first;
        $second = (float) $second;

        return is_finite($first) && is_finite($second) && $first > 0 && $second > 0
            && abs($first - $second) <= 0.0001;
    }
}
