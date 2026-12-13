<?php

namespace App\Jobs;

use App\Models\MatchScenarioLesson;
use App\Services\MatchScenarioResult;
use App\Services\MatchScenarioReviewWriter;
use App\Services\MatchScenarioWriter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class ReviewMatchScenario implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 75;

    public int $uniqueFor = 300;

    public function __construct(public int $lessonId)
    {
        $this->onQueue(config('match_scenarios.review_queue'));
    }

    public function uniqueId(): string
    {
        return 'match-scenario-review:'.$this->lessonId;
    }

    public function handle(MatchScenarioResult $results, MatchScenarioReviewWriter $writer): void
    {
        if (! config('match_scenarios.enabled') || ! app(MatchScenarioWriter::class)->ready()) {
            return;
        }
        $lock = Cache::lock($this->uniqueId().':working', 85);
        if (! $lock->get()) {
            $this->release(15);

            return;
        }
        try {
            $lesson = MatchScenarioLesson::query()->find($this->lessonId);
            if ($lesson === null || in_array($lesson->status, ['ready', 'not_assessable'], true) || $lesson->attempts >= 3 || $lesson->kickoff_at->isFuture()) {
                return;
            }
            $snapshot = $lesson->analysis_snapshot;
            if (empty($snapshot['decision']['main'])) {
                $lesson->update(['status' => 'not_assessable', 'failure_code' => 'no_main_scenario']);

                return;
            }
            $result = $lesson->result_snapshot ?? $results->find($snapshot);
            if ($result === null) {
                $lesson->update(['status' => 'awaiting_result', 'failure_code' => 'confirmed_settlement_unavailable']);

                return;
            }
            $lesson->update(['status' => 'processing', 'result_snapshot' => $result, 'was_correct' => $result['was_correct'], 'attempts' => $lesson->attempts + 1]);
            try {
                $response = $writer->write($snapshot, $result);
            } catch (Throwable) {
                $lesson->update(['status' => 'failed', 'failure_code' => 'review_generation_failed']);
                if ($lesson->attempts < 3) {
                    $this->release(60);
                }

                return;
            }
            $lesson->update($response + ['status' => 'ready', 'completed_at' => now(), 'failure_code' => null]);
        } finally {
            $lock->release();
        }
    }
}
