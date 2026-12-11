<?php

namespace App\Services;

class MatchVolumeRating
{
    public function __construct(private OddsMonitorSnapshot $monitor) {}

    /** @return array<string, mixed> */
    public function snapshot(string $day, string $market, string $timezone, string $sport): array
    {
        $snapshot = $this->monitor->snapshot($day, $market, 'time', $timezone, $sport);
        foreach ($snapshot['matches'] as &$match) {
            foreach ($match['cells'] as &$cell) {
                unset($cell['pinnacle']);
            }
            unset($cell);
            $match['concentrated'] = collect($match['cells'])->contains(static fn (array $cell): bool => is_numeric($cell['matched_share'] ?? null) && $cell['matched_share'] >= 90);
        }
        unset($match);
        usort($snapshot['matches'], static fn (array $a, array $b): int => ($b['concentrated'] <=> $a['concentrated'])
            ?: (($b['matched_total'] ?? -1) <=> ($a['matched_total'] ?? -1))
            ?: ($a['starts_at'] <=> $b['starts_at']) ?: strcmp($a['id'], $b['id']));
        unset($snapshot['pinnacle_feed']);

        return $snapshot;
    }
}
