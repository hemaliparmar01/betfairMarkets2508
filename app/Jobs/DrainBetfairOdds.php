<?php

namespace App\Jobs;

use App\Console\Commands\ListenBetfairOdds;
use App\Exceptions\BetfairCacheBusy;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairPendingOdds;
use DateTimeInterface;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class DrainBetfairOdds implements ShouldBeUnique, ShouldQueue
{
    use Queueable;

    public int $tries = 60;

    public int $timeout = 60;

    public int $uniqueFor = 3600;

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
            return;
        }
        $owner = $this->job?->uuid();
        $ownerKey = 'Betfair:drain-chain:'.$this->sport;
        try {
            if ($owner !== null) {
                Cache::store('redis')->add($ownerKey, $owner, 75);
                if (Cache::store('redis')->get($ownerKey) !== $owner) {
                    return;
                }
                Cache::store('redis')->put($ownerKey, $owner, 75);
            }
            $inbox = app(BetfairOddsInbox::class);
            if (! $pending->handoff($this->sport, $inbox)) {
                $this->release(1);

                return;
            }
            $readStartedAt = microtime(true);
            $records = $inbox->nextBatch($this->sport, limit: 100, distinctSequences: true, includePartialEvents: true);
            $batchReadMs = round((microtime(true) - $readStartedAt) * 1000, 1);
            if ($records === []) {
                if ($pending->hasLegacy($this->sport) || $inbox->hasPending($this->sport)) {
                    $this->release(0);
                }

                return;
            }
            $first = $records[0];
            $events = [];
            $sequences = [];
            $cursorAdvances = [];
            foreach ($records as $record) {
                $events[$record['id']] = $record['event'];
                $sequences[$record['id']] = $record['sequence'];
                $cursorAdvances[$record['id']] = $record['advance_cursor'];
            }
            $processor = new ProcessBetfairOdds($this->sport, $first['feed'], $events,
                $first['sequence'], min(array_column($records, 'latest_received_at')), $first['advance_cursor'], $sequences, $cursorAdvances);
            $processor->batchReadMs = $batchReadMs;
            $processor->batchPayloadBytes = $first['batch_bytes'] ?? 0;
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
            foreach ($records as $record) {
                $inbox->acknowledge($this->sport, $record['receipt']);
            }
            if ($pending->hasLegacy($this->sport) || $inbox->hasPending($this->sport)) {
                $this->release(0);
            }
        } finally {
            if ($owner !== null && ! $this->job->isReleased() && Cache::store('redis')->get($ownerKey) === $owner) {
                Cache::store('redis')->forget($ownerKey);
            }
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
