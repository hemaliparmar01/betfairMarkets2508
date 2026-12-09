<?php

namespace App\Jobs;

use App\Http\Controllers\Users\Football\FootballController;
use App\Services\OddsMonitorDrops;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class ResolveOddsMonitorMatches implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public int $uniqueFor = 60;

    /** @param list<string> $eventIds */
    public function __construct(public array $eventIds)
    {
        $this->onConnection('sports-realtime')->onQueue('sports-recovery');
    }

    public function uniqueId(): string
    {
        $ids = $this->eventIds;
        sort($ids);

        return 'odds-monitor-mapping:'.hash('sha256', implode('|', $ids));
    }

    public function handle(OddsMonitorDrops $history): void
    {
        $source = getInRedis('Pinnacle:drops', readOnly: true) ?? [];
        $wanted = array_fill_keys($this->eventIds, true);
        $drops = array_values(array_filter($source['signals'] ?? $source['alerts'] ?? [], static function (array $drop) use ($wanted): bool {
            $identity = OddsMonitorDrops::identity($drop);
            $start = $drop['starts'] ?? $drop['start'] ?? 0;
            $start = is_numeric($start) ? (int) $start : (int) strtotime((string) $start);

            if ($start > 100000000000) {
                $start = intdiv($start, 1000);
            }

            return $identity !== null && isset($wanted[$identity['pinnacle_event_id']]) && ($start === 0 || $start + 180 > now()->timestamp);
        }));
        $history->capture($drops);
        foreach (array_chunk(array_slice($drops, 0, 25), 25) as $batch) {
            app(FootballController::class)->marketActivity(['alerts' => $batch, 'signals' => $source['signals'] ?? $drops], true, false);
            $history->capture($batch);
        }
    }

    public function backoff(): array
    {
        return [5, 15, 30];
    }
}
