<?php

namespace App\Services;

use App\Models\MatchResultMapping;
use Illuminate\Support\Facades\DB;

class MatchScenarioResultSource
{
    public function resolve(array $snapshot): ?array
    {
        $sport = $snapshot['sport'];
        $table = OddsMonitorMarkets::SPORTS[$sport][1] ?? null;
        if ($table === null) {
            return null;
        }
        $mapping = MatchResultMapping::query()->where('sport', $sport)->where('betfair_match_id', $snapshot['event_id'])->first();
        if ($mapping === null) {
            $linked = DB::table($table.'_matches')->where('betfair_match_id', $snapshot['event_id'])
                ->where('start_timestamp', $snapshot['kickoff'])->whereNotNull('sports_api_pro_match_id')->limit(2)->get();
            $method = 'existing_id';
            if ($linked->count() !== 1) {
                $method = 'fuzzy';
                $linked = DB::table($table.'_matches')->whereBetween('start_timestamp', [$snapshot['kickoff'] - 300, $snapshot['kickoff'] + 300])
                    ->whereNotNull('sports_api_pro_match_id')->get()->filter(fn (object $row): bool => $this->same($row->team1, $snapshot['home'])
                        && $this->same($row->team2, $snapshot['away'])
                        && FootballFixtureNames::similarity((string) $row->tournament, (string) $snapshot['league']) >= 80);
            }
            $ids = $linked->pluck('sports_api_pro_match_id')->unique();
            if ($ids->count() !== 1) {
                return null;
            }
            $row = $linked->first();
            if (! $this->same($row->team1, $snapshot['home']) || ! $this->same($row->team2, $snapshot['away'])) {
                return null;
            }
            $providerId = (string) $ids->first();
            if (MatchResultMapping::query()->where('sport', $sport)->where('provider', 'sports-api-pro')->where('provider_match_id', $providerId)->exists()) {
                return null;
            }
            $mapping = MatchResultMapping::query()->firstOrCreate(['sport' => $sport, 'betfair_match_id' => $snapshot['event_id']],
                ['provider' => 'sports-api-pro', 'provider_match_id' => $providerId, 'method' => $method,
                    'home' => $snapshot['home'], 'away' => $snapshot['away'], 'kickoff_at' => $snapshot['kickoff']]);
        }
        if (abs($mapping->kickoff_at->timestamp - $snapshot['kickoff']) > 300
            || ! $this->same($mapping->home, $snapshot['home']) || ! $this->same($mapping->away, $snapshot['away'])) {
            return null;
        }
        if ($mapping->result !== null) {
            return $mapping->result;
        }
        $stored = DB::table($table.'_matches')->where('sports_api_pro_match_id', $mapping->provider_match_id)
            ->whereBetween('start_timestamp', [$snapshot['kickoff'] - 300, $snapshot['kickoff'] + 300])->where('result_status', 'Finished')->limit(2)->get();
        if ($stored->count() === 1 && $this->same($stored[0]->team1, $snapshot['home']) && $this->same($stored[0]->team2, $snapshot['away'])) {
            $payload = json_decode($stored[0]->payload, true);
            if (is_array($payload) && ($payload['result_status'] ?? null) === 'Finished') {
                return $payload;
            }
        }
        if ($mapping->last_checked_at?->greaterThan(now()->subMinutes(30))) {
            return null;
        }
        $mapping->update(['last_checked_at' => now()]);
        // Other sports retain their existing database sync until their settlement adapters are confirmed.
        if ($sport !== 'football' || ! config('match_scenarios.results_api_key') || ! ctype_digit($mapping->provider_match_id)) {
            return null;
        }
        $response = $this->fetchFootball($mapping->provider_match_id);
        $event = is_array($response) ? ($response['data'] ?? null) : null;
        if (! is_array($event) || (string) ($event['id'] ?? '') !== $mapping->provider_match_id
            || abs((int) ($event['startTimestamp'] ?? 0) - $snapshot['kickoff']) > 300
            || ! $this->same((string) data_get($event, 'homeTeam.name', ''), $snapshot['home'])
            || ! $this->same((string) data_get($event, 'awayTeam.name', ''), $snapshot['away'])
            || data_get($event, 'status.type') !== 'finished') {
            return null;
        }
        $result = ['result_status' => 'Finished', 'minutes_status' => data_get($event, 'status.description', ''),
            'home_score_data' => $event['homeScore'] ?? [], 'away_score_data' => $event['awayScore'] ?? [],
            'home_score' => data_get($event, 'homeScore.current'), 'away_score' => data_get($event, 'awayScore.current'),
            'timeline' => ['clock' => ['status_code' => data_get($event, 'status.code')]],
            'provider' => 'sports-api-pro', 'provider_match_id' => $mapping->provider_match_id];
        $mapping->update(['result' => $result]);

        return $result;
    }

    public function fetchFootball(string $providerId): mixed
    {
        return ApiCall('https://api.sportsapipro.com/v2/football/match/'.$providerId,
            ['x-api-key' => config('match_scenarios.results_api_key')], ['connect_timeout' => 3, 'timeout' => 15, 'low_priority' => true]);
    }

    private function same(string $left, string $right): bool
    {
        return FootballFixtureNames::squad($left) === FootballFixtureNames::squad($right)
            && FootballFixtureNames::similarity($left, $right) >= 90;
    }
}
