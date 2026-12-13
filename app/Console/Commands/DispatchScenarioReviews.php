<?php

namespace App\Console\Commands;

use App\Jobs\ReviewMatchScenario;
use App\Models\MatchScenario;
use App\Models\MatchScenarioLesson;
use Illuminate\Console\Command;

class DispatchScenarioReviews extends Command
{
    protected $signature = 'scenarios:review-results';

    protected $description = 'Capture published daily scenarios and queue automated post-match reviews';

    public function handle(): int
    {
        $timezone = config('match_scenarios.review_timezone');
        $cutoff = now($timezone)->startOfDay()->utc();
        $stages = ['final' => 0, 'preliminary' => 1];
        MatchScenario::query()->where('status', 'ready')->where('kickoff_at', '<', $cutoff)
            ->where('publish_at', '<=', now())->orderByRaw("CASE WHEN stage = 'final' THEN 0 ELSE 1 END")->orderBy('id')
            ->chunk(100, function ($scenarios) use ($stages): void {
                foreach ($scenarios as $scenario) {
                    $snapshot = ['sport' => $scenario->sport, 'event_id' => $scenario->event_id, 'home' => $scenario->home, 'away' => $scenario->away,
                        'league' => $scenario->league, 'kickoff' => $scenario->kickoff_at->timestamp, 'level' => $scenario->level,
                        'stage' => $scenario->stage, 'decision' => $scenario->decision, 'evidence' => $scenario->evidence,
                        'content' => $scenario->content, 'settings_snapshot' => $scenario->settings_snapshot];
                    $values = ['match_scenario_id' => $scenario->id, 'stage' => $scenario->stage, 'level' => $scenario->level,
                        'home' => $scenario->home, 'away' => $scenario->away, 'league' => $scenario->league,
                        'kickoff_at' => $scenario->kickoff_at, 'analysis_snapshot' => $snapshot];
                    $lesson = MatchScenarioLesson::query()->firstOrCreate(['sport' => $scenario->sport, 'event_id' => $scenario->event_id], $values);
                    if ($lesson->attempts === 0 && $lesson->status !== 'ready' && ($stages[$scenario->stage] ?? 2) < ($stages[$lesson->stage] ?? 2)) {
                        $lesson->update($values + ['status' => 'awaiting_result', 'failure_code' => null]);
                    }
                }
            });
        if (config('match_scenarios.enabled')) {
            MatchScenarioLesson::query()->whereIn('status', ['awaiting_result', 'pending', 'failed'])
                ->where('attempts', '<', 3)->where('kickoff_at', '>=', now()->subDays(14))
                ->lazyById(100)->each(static fn (MatchScenarioLesson $lesson) => ReviewMatchScenario::dispatch($lesson->id));
        }
        $this->info('Published scenarios captured; eligible result reviews queued. Missing scores remain pending. Rules were not changed.');

        return self::SUCCESS;
    }
}
