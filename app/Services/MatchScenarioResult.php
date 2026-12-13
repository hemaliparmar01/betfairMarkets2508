<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

class MatchScenarioResult
{
    /** @return array<string, mixed>|null */
    public function find(array $snapshot): ?array
    {
        $sport = $snapshot['sport'];
        $table = OddsMonitorMarkets::SPORTS[$sport][1] ?? null;
        if ($table === null) {
            return null;
        }
        $external = app(MatchScenarioResultSource::class)->resolve($snapshot);
        $matches = DB::table($table.'_matches')->where('betfair_match_id', $snapshot['event_id'])
            ->where('start_timestamp', $snapshot['kickoff'])->limit(2)->get(['team1', 'team2', 'result_status', 'payload']);
        $payload = $external;
        if ($payload === null) {
            if ($matches->count() !== 1 || $matches[0]->result_status !== 'Finished') {
                return null;
            }
            $fixture = $matches[0];
            if (FootballFixtureNames::similarity($fixture->team1, $snapshot['home']) < 90
                || FootballFixtureNames::similarity($fixture->team2, $snapshot['away']) < 90) {
                return null;
            }
            $payload = json_decode($fixture->payload, true);
        }
        if (! is_array($payload) || ($payload['result_status'] ?? null) !== 'Finished') {
            return null;
        }
        $description = implode(' ', array_filter([$payload['minutes_status'] ?? '', $payload['match_status_description'] ?? '',
            data_get($payload, 'timeline.clock.status_description', '')], 'is_string'));
        if (preg_match('/cancel|abandon|postpon|suspend|retir|walkover|no result|award/iu', $description)) {
            return null;
        }
        $selection = $snapshot['decision']['main'] ?? null;
        if ($selection === null) {
            return null;
        }
        $score = null;
        $winner = null;
        $basis = null;
        if ($sport === 'football' || $sport === 'icehockey') {
            $score = $this->regulationScore($payload, $sport, $description);
            if ($score === null) {
                return null;
            }
            $winner = $score['home'] === $score['away'] ? 'draw' : ($score['home'] > $score['away'] ? 'home' : 'away');
            $basis = $sport === 'football' ? '90_minutes_including_stoppage' : '60_minutes_regulation';
        } else {
            if ($selection['market'] !== 'match' || ! in_array((int) ($payload['winner_code'] ?? 0), [1, 2], true)) {
                return null;
            }
            $home = data_get($payload, 'home_score_data.current');
            $away = data_get($payload, 'away_score_data.current');
            if (! is_numeric($home) || ! is_numeric($away) || $home < 0 || $away < 0) {
                return null;
            }
            $score = ['home' => $home + 0, 'away' => $away + 0];
            $winner = (int) $payload['winner_code'] === 1 ? 'home' : 'away';
            $basis = 'provider_confirmed_match_winner';
        }
        $correct = $this->correct($sport, $selection, $score, $winner);
        if ($correct === null) {
            return null;
        }

        return ['status' => 'Finished', 'final_score' => $score, 'score_basis' => $basis, 'winner' => $winner,
            'was_correct' => $correct, 'checked_at' => now()->toIso8601String()];
    }

    /** @return array{home: int, away: int}|null */
    private function regulationScore(array $payload, string $sport, string $description): ?array
    {
        $score = $this->pair(data_get($payload, 'home_score_data.normaltime'), data_get($payload, 'away_score_data.normaltime'));
        if ($score !== null) {
            return $score;
        }
        if ($sport === 'football') {
            foreach (data_get($payload, 'timeline.events', []) as $event) {
                if (strtoupper(trim((string) ($event['text'] ?? ''))) === 'FT') {
                    $score = $this->pair($event['home_score'] ?? $event['homeScore'] ?? null, $event['away_score'] ?? $event['awayScore'] ?? null);
                    if ($score !== null) {
                        return $score;
                    }
                }
            }
            if (preg_match('/extra|penalt|\bAET\b|\bAP\b/iu', $description)) {
                return null;
            }
            if ((int) data_get($payload, 'timeline.clock.status_code', 0) === 100) {
                return $this->pair($payload['home_score'] ?? null, $payload['away_score'] ?? null);
            }
        }
        $count = $sport === 'football' ? 2 : 3;
        $home = $away = 0;
        for ($period = 1; $period <= $count; $period++) {
            $score = $this->pair(data_get($payload, 'home_score_data.period'.$period), data_get($payload, 'away_score_data.period'.$period));
            if ($score === null) {
                return null;
            }
            $home += $score['home'];
            $away += $score['away'];
        }

        return compact('home', 'away');
    }

    /** @return array{home: int, away: int}|null */
    private function pair(mixed $home, mixed $away): ?array
    {
        foreach ([$home, $away] as $value) {
            if (! is_numeric($value) || (float) $value < 0 || (float) $value !== (float) (int) $value) {
                return null;
            }
        }

        return ['home' => (int) $home, 'away' => (int) $away];
    }

    private function correct(string $sport, array $selection, array $score, string $winner): ?bool
    {
        if ($selection['market'] === 'match') {
            return in_array($selection['selection'], ['home', 'draw', 'away'], true) ? $selection['selection'] === $winner : null;
        }
        if ($sport !== 'football') {
            return null;
        }
        if ($selection['market'] === 'double_chance') {
            return match ($selection['selection']) {
                '1X' => in_array($winner, ['home', 'draw'], true),
                'X2' => in_array($winner, ['draw', 'away'], true),
                default => null,
            };
        }
        $sum = $score['home'] + $score['away'];
        if ($selection['market'] === 'btts' && in_array($selection['selection'], ['yes', 'no'], true)) {
            $both = $score['home'] > 0 && $score['away'] > 0;

            return $selection['selection'] === 'yes' ? $both : ! $both;
        }
        if (in_array($selection['market'], ['0.5', '1.5', '2.5', '3.5', '4.5'], true) && in_array($selection['selection'], ['over', 'under'], true)) {
            return $selection['selection'] === 'over' ? $sum > (float) $selection['market'] : $sum < (float) $selection['market'];
        }

        return null;
    }
}
