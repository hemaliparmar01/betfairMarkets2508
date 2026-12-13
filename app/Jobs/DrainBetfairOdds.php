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
use Throwable;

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
        $drainStartedAt = microtime(true);
        $stage = function (string $name, array $context = []) use ($drainStartedAt): void {
            Cache::store('redis')->put('Betfair:drain-state:'.$this->sport, [
                'stage' => $name, 'at' => microtime(true), 'pid' => getmypid(),
                'elapsed_ms' => round((microtime(true) - $drainStartedAt) * 1000, 1),
            ] + $context, 600);
        };
        try {
            if ($owner !== null) {
                Cache::store('redis')->add($ownerKey, $owner, 75);
                if (Cache::store('redis')->get($ownerKey) !== $owner) {
                    return;
                }
                Cache::store('redis')->put($ownerKey, $owner, 75);
            }
            $inbox = app(BetfairOddsInbox::class);
            $stage('legacy_handoff');
            $legacyComplete = $pending->handoff($this->sport, $inbox);
            $stage('reading_inbox', ['legacy_remaining' => ! $legacyComplete]);
            $readStartedAt = microtime(true);
            $batchLimit = $this->sport === 'football' ? 10 : 100;
            $payloadLimit = $this->sport === 'football' ? 1048576 : 8388608;
            $records = $inbox->nextBatch($this->sport, limit: $batchLimit, distinctSequences: true, includePartialEvents: true, maxPayloadBytes: $payloadLimit);
            $batchReadMs = round((microtime(true) - $readStartedAt) * 1000, 1);
            if ($records === []) {
                if (! $legacyComplete || $pending->hasLegacy($this->sport) || $inbox->hasPending($this->sport)) {
                    $stage('pending_without_readable_batch');
                    $this->release($legacyComplete ? 0 : 1);
                } else {
                    $stage('idle');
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
                $stage('processing_batch', ['events' => count($events), 'batch_read_ms' => $batchReadMs, 'batch_payload_bytes' => $processor->batchPayloadBytes, 'batch_event_limit' => $batchLimit, 'batch_payload_limit' => $payloadLimit]);
                $processor->handle($listener);
            } catch (BetfairCacheBusy) {
                if (Cache::store('redis')->add('Betfair:busy-warning:'.$this->sport, true, 30)) {
                    Log::warning('Betfair cache writer is busy; latest odds remain pending.', ['sport' => $this->sport]);
                }
                $stage('cache_busy');
                $this->release(2);

                return;
            }
            if (! $processor->completed) {
                $stage('processor_lock_busy');
                $this->release(2);

                return;
            }
            $stage('acknowledging_batch', ['events' => count($events)]);
            foreach ($records as $record) {
                $inbox->acknowledge($this->sport, $record['receipt']);
            }
            if (! $legacyComplete || $pending->hasLegacy($this->sport) || $inbox->hasPending($this->sport)) {
                $stage('continuing', ['events' => count($events)]);
                $this->release(0);
            } else {
                $stage('caught_up', ['events' => count($events)]);
            }
        } catch (Throwable $error) {
            $stage('failed', ['exception_class' => $error::class]);
            throw $error;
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
