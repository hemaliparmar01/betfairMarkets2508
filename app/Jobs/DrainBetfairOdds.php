<?php

namespace App\Jobs;

use App\Console\Commands\ListenBetfairOdds;
use App\Exceptions\BetfairCacheBusy;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairPendingOdds;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DrainBetfairOdds implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 60;

    public int $timeout = 60;

    public int $uniqueFor = 120;

    public function __construct(public string $sport)
    {
        $queue = $sport === 'horseracing' ? config('services.horseracing_ingestion_queue', 'realtime-horseracing') : 'realtime-'.$sport;
        $this->onConnection('sports-realtime')->onQueue($queue);
    }

    public function uniqueId(): string
    {
        return 'betfair-pending-'.$this->sport;
    }

    public function uniqueVia(): Repository
    {
        return Cache::store('redis');
    }

    public function handle(BetfairPendingOdds $pending, ListenBetfairOdds $listener): void
    {
        $lock = Cache::store('redis')->lock('Betfair:drain:'.$this->sport, 75);
        if (! $lock->get()) {
            $this->release(2);

            return;
        }
        try {
            $inbox = app(BetfairOddsInbox::class);
            if (! $pending->handoff($this->sport, $inbox)) {
                $this->release(1);

                return;
            }
            $record = $inbox->next($this->sport);
            if ($record === null) {
                return;
            }
            $processor = new ProcessBetfairOdds($this->sport, $record['feed'], [$record['id'] => $record['event']],
                $record['sequence'], $record['latest_received_at'], $record['advance_cursor']);
            try {
                $processor->handle($listener);
            } catch (BetfairCacheBusy) {
                if (Cache::store('redis')->add('Betfair:busy-warning:'.$this->sport, true, 30)) {
                    Log::warning('Betfair cache writer is busy; latest odds remain pending.', ['sport' => $this->sport]);
                }
                $this->release(2);

                return;
            }
            if (! $processor->completed) {
                $this->release(2);

                return;
            }
            $inbox->acknowledge($this->sport, $record['receipt']);
            if ($pending->status($this->sport)['pending_events'] > 0) {
                $this->release(0);
            }
        } finally {
            $lock->release();
        }
    }

    public function retryUntil(): DateTimeInterface
    {
        return now()->addDay();
    }

    public function backoff(): array
    {
        return [1, 1, 2, 5];
    }
}
