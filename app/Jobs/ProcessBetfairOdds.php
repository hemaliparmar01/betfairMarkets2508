<?php

namespace App\Jobs;

use App\Console\Commands\ListenBetfairOdds;
use App\Exceptions\BetfairCacheBusy;
use App\Services\SportsMatchCache;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class ProcessBetfairOdds implements ShouldQueue
{
    use Queueable;

    public bool $completed = false;

    public bool $advanceCursor = true;

    public float $batchReadMs = 0;

    public int $batchPayloadBytes = 0;

    /** @var array<string|int, int> */
    public array $eventSequences = [];

    /** @var array<string|int, bool> */
    public array $eventCursorAdvances = [];

    public int $tries = 60;

    public int $timeout = 60;

    /**
     * @param  array<string|int, array<string, mixed>>  $events
     * @param  array<string|int, int>  $eventSequences
     * @param  array<string|int, bool>  $eventCursorAdvances
     */
    public function __construct(public string $sport, public string $feed, public array $events, public int $sequence, public float $receivedAt, bool $advanceCursor = true, array $eventSequences = [], array $eventCursorAdvances = [])
    {
        $this->advanceCursor = $advanceCursor;
        $this->eventSequences = $eventSequences;
        $this->eventCursorAdvances = $eventCursorAdvances;
        $queue = $sport === 'horseracing' ? config('services.horseracing_ingestion_queue', 'realtime-horseracing') : 'realtime-'.$sport;
        $this->onConnection('sports-realtime')->onQueue($queue);
    }

    public function handle(ListenBetfairOdds $listener): void
    {
        $this->completed = false;
        $store = Cache::store('redis');
        $lock = $store->lock('Betfair:processor:'.$this->sport, 75);
        if (! $lock->get()) {
            $this->release(1);

            return;
        }
        $startedAt = microtime(true);
        try {
            $events = array_filter($this->events, fn (array $event, string|int $id): bool => (int) $store->get($this->cursor((string) $id), 0) < $this->eventSequence($id) || $this->terminalRace($event), ARRAY_FILTER_USE_BOTH);
            if ($events === []) {
                $this->completed = true;

                return;
            }
            foreach ($events as $id => $event) {
                if ((int) $store->get($this->cursor((string) $id), 0) >= $this->eventSequence($id) && $this->terminalRace($event)) {
                    $events[$id] = ['removed' => true];
                }
            }
            $remaining = $listener->processQueuedChanges($this->feed, $events);
            foreach (array_diff_key($events, $remaining) as $id => $event) {
                if ($this->eventCursorAdvances[$id] ?? $this->advanceCursor) {
                    $store->put($this->cursor((string) $id), max($this->eventSequence($id), (int) $store->get($this->cursor((string) $id), 0)), 86400);
                }
            }
            if ($remaining !== []) {
                throw new BetfairCacheBusy('Betfair cache write is busy; pending updates will be retried.');
            }
            $this->completed = true;
            $completedAt = microtime(true);
            $health = ['received_at' => $this->receivedAt, 'started_at' => $startedAt, 'completed_at' => $completedAt,
                'queue_delay_ms' => round(($startedAt - $this->receivedAt) * 1000, 1),
                'processing_ms' => round(($completedAt - $startedAt) * 1000, 1), 'memory_mb' => round(memory_get_usage(true) / 1048576, 1), 'sequence' => $this->sequence,
                'event_count' => count($events), 'partial_event_count' => count(array_filter(array_keys($events), fn (string|int $id): bool => ! ($this->eventCursorAdvances[$id] ?? $this->advanceCursor))),
                'processing_phases' => $listener->processingPhases(),
                'batch_read_ms' => $this->batchReadMs, 'batch_payload_bytes' => $this->batchPayloadBytes];
            $store->put('Betfair:processing:'.$this->sport, $health, 86400);
            if ($health['queue_delay_ms'] > 2000 && $store->add('Betfair:processing-warning:'.$this->sport, true, 30)) {
                Log::warning('Betfair sport processing is delayed.', ['sport' => $this->sport] + $health);
            }
        } finally {
            $lock->release();
            foreach (['Football', 'Tennis', 'Basketball', ...array_keys(SportsMatchCache::SPORTS)] as $prefix) {
                sportsMatchRecordCache($prefix.':matches', activeOnly: false)?->releaseReadSnapshot();
            }
        }
    }

    public function backoff(): array
    {
        return [1, 1, 2, 5];
    }

    /** @param array<string, mixed> $event */
    private function terminalRace(array $event): bool
    {
        if (! in_array($this->sport, ['horseracing', 'greyhounds'], true)) {
            return false;
        }
        do {
            if (($event['removed'] ?? false) || ($event['win_market_status'] ?? '') === 'CLOSED') {
                return true;
            }
            $event = $event['_next_event'] ?? [];
        } while ($event !== []);

        return false;
    }

    private function cursor(string $id): string
    {
        return 'Betfair:processed:'.$this->sport.':'.$this->feed.':'.$id;
    }

    private function eventSequence(string|int $id): int
    {
        return $this->eventSequences[$id] ?? $this->sequence;
    }
}
