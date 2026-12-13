<?php

namespace App\Jobs;

use App\Models\MatchScenario;
use App\Services\MatchScenarioWriter;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Throwable;

class GenerateMatchScenario implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 55;

    public int $uniqueFor = 180;

    public function __construct(public int $scenarioId)
    {
        $this->onQueue(config('match_scenarios.queue'));
    }

    public function uniqueId(): string
    {
        return 'match-scenario:'.$this->scenarioId;
    }

    public function handle(MatchScenarioWriter $writer): void
    {
        if (! config('match_scenarios.enabled') || ! $writer->ready()) {
            return;
        }
        $lock = Cache::lock($this->uniqueId().':working', 65);
        if (! $lock->get()) {
            $this->release(10);

            return;
        }
        try {
            $scenario = MatchScenario::query()->find($this->scenarioId);
            if ($scenario === null || $scenario->status === 'ready' || $scenario->attempts >= 3
                || $scenario->kickoff_at->isPast() || ($scenario->stage === 'final' && now()->greaterThanOrEqualTo($scenario->publish_at))) {
                return;
            }
            $remaining = $scenario->kickoff_at->timestamp - now()->timestamp;
            $window = $scenario->stage === 'final' ? [12 * 60, 15 * 60] : [58 * 60, 62 * 60];
            if ($scenario->attempts === 0 && ($remaining < $window[0] || $remaining > $window[1])) {
                $scenario->update(['status' => 'failed', 'failure_code' => 'start_window_missed']);

                return;
            }
            $scenario->update(['status' => 'processing', 'attempts' => $scenario->attempts + 1]);
            try {
                $previousLevel = $scenario->stage === 'final' ? MatchScenario::query()->where('sport', $scenario->sport)
                    ->where('event_id', $scenario->event_id)->where('stage', 'preliminary')->where('status', 'ready')
                    ->where('publish_at', '<=', now())->value('level') : null;
                $result = $writer->write($scenario->evidence, $scenario->decision, $scenario->settings_snapshot['system_prompt'], $previousLevel);
            } catch (Throwable $error) {
                $code = preg_match('/^(?:provider_http_[1-5][0-9]{2}|provider_unavailable|fallback_unavailable|provider_invalid_response|invalid_content|decision_mismatch|invalid_localization)$/', $error->getMessage())
                    ? $error->getMessage() : 'generation_failed';
                $scenario->update(['status' => 'failed', 'failure_code' => $code]);
                throw $error;
            }
            $scenario->refresh();
            if ($scenario->kickoff_at->isPast() || ($scenario->stage === 'final' && now()->greaterThanOrEqualTo($scenario->publish_at))) {
                $scenario->update(['status' => 'failed', 'failure_code' => 'deadline_missed']);

                return;
            }
            $scenario->update($result + ['status' => 'ready', 'completed_at' => now(), 'failure_code' => null]);
        } finally {
            $lock->release();
        }
    }

    public function backoff(): array
    {
        return [20, 40];
    }
}
