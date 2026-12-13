<?php

namespace App\Console\Commands;

use Amp\Websocket\Client\Rfc6455ConnectionFactory;
use Amp\Websocket\Client\Rfc6455Connector;
use Amp\Websocket\Client\WebsocketConnection;
use Amp\Websocket\Client\WebsocketHandshake;
use Amp\Websocket\PeriodicHeartbeatQueue;
use Amp\Websocket\WebsocketCloseCode;
use Amp\Websocket\WebsocketTimestamp;
use App\Events\AmericanFootballSportsScoreUpdated;
use App\Events\BaseballSportsScoreUpdated;
use App\Events\BasketballSportsScoreUpdated;
use App\Events\CricketSportsScoreUpdated;
use App\Events\FootballSportsScoreUpdated;
use App\Events\GreyhoundsSportsScoreUpdated;
use App\Events\HorseRacingSportsScoreUpdated;
use App\Events\IceHockeySportsScoreUpdated;
use App\Events\TennisSportsScoreUpdated;
use App\Http\Controllers\Users\AmericanFootball\AmericanFootballSyncController;
use App\Http\Controllers\Users\Baseball\BaseballSyncController;
use App\Http\Controllers\Users\Basketball\BasketballSyncController;
use App\Http\Controllers\Users\Cricket\CricketSyncController;
use App\Http\Controllers\Users\Football\FootballSyncController;
use App\Http\Controllers\Users\Greyhounds\GreyhoundsSyncController;
use App\Http\Controllers\Users\HorseRacing\HorseRacingSyncController;
use App\Http\Controllers\Users\IceHockey\IceHockeySyncController;
use App\Http\Controllers\Users\Tennis\TennisSyncController;
use App\Jobs\DrainBetfairOdds;
use App\Models\FootballMarket;
use App\Models\FootballMatch;
use App\Services\BetfairOddsInbox;
use App\Services\BetfairOrderBook;
use App\Services\FootballMatchCache;
use App\Services\MarketActivityStream;
use App\Services\SportsMatchCache;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Revolt\EventLoop;
use Throwable;

use function Amp\delay;
use function Amp\Websocket\Client\connect;
use function Amp\Websocket\Client\websocketConnector;

class ListenBetfairOdds extends Command
{
    protected $signature = 'betfair:listen';

    protected $aliases = ['football:odds-listen'];

    protected $description = 'Listen to Betfair odds updates for all supported sports';

    private float $lastHealthHeartbeat = 0;

    private bool $dispatchingPendingChanges = false;

    /** @var array<string, array{int, int}> */
    private array $feedSequences = [];

    private float $connectionStartedAt = 0;

    /** @var array<string, mixed> */
    private array $horseFrameDiagnostics = [];

    private float $lastHorseDiagnosticsWrite = 0;

    public function handle(): int
    {
        $lockSeconds = 120;
        $listenerLock = Cache::store('redis')->lock('Football:betfair-odds-listener', $lockSeconds);
        if (! $listenerLock->get()) {
            $this->warn('Waiting for the previous Betfair Odds listener lock.');

            try {
                $listenerLock->betweenBlockedAttemptsSleepFor(2000)->block($lockSeconds + 5);
            } catch (LockTimeoutException) {
                $this->warn('Betfair Odds listener is already running.');

                return self::SUCCESS;
            }
        }

        $lastRenewedAt = hrtime(true);
        $ownsListenerLock = true;
        EventLoop::repeat(60, function () use ($listenerLock, $lockSeconds, &$lastRenewedAt, &$ownsListenerLock): void {
            $renewalStartedAt = hrtime(true);
            $exception = null;
            try {
                $ownsListenerLock = $listenerLock->refresh($lockSeconds);
            } catch (Throwable $e) {
                $ownsListenerLock = false;
                $exception = $e::class;
            }
            if (! $ownsListenerLock) {
                Log::critical('Betfair Odds listener lost its singleton lock and is stopping.', [
                    'reason' => $exception === null ? 'ownership_not_confirmed' : 'renewal_exception',
                    'exception' => $exception,
                    'seconds_since_renewal' => round(($renewalStartedAt - $lastRenewedAt) / 1e9, 2),
                    'renewal_ms' => round((hrtime(true) - $renewalStartedAt) / 1e6, 2),
                ]);
                exit(self::FAILURE);
            }
            $lastRenewedAt = $renewalStartedAt;
        });
        $socket = null;
        register_shutdown_function(static function () use ($listenerLock, &$socket, &$ownsListenerLock): void {
            try {
                $socket?->close();
            } catch (Throwable $e) {
                Log::warning('Betfair Odds WebSocket shutdown close failed.', [
                    'message' => $e->getMessage(),
                ]);
            } finally {
                try {
                    if ($ownsListenerLock) {
                        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => time()], 86400);
                    }
                } finally {
                    try {
                        $listenerLock->release();
                    } catch (Throwable $e) {
                        Log::warning('Betfair Odds listener singleton lock release failed', ['exception' => $e::class]);
                    }
                }
            }
        });

        $stopListener = static function (): void {
            exit(self::SUCCESS);
        };
        EventLoop::onSignal(SIGINT, $stopListener);
        EventLoop::onSignal(SIGTERM, $stopListener);

        $key = GetBetfairKey();

        if (! $key) {
            $this->error('BETFAIR_API_KEY is missing.');

            return self::FAILURE;
        }

        websocketConnector(new Rfc6455Connector(
            connectionFactory: new Rfc6455ConnectionFactory(heartbeatQueue: new PeriodicHeartbeatQueue(heartbeatPeriod: 20))
        ));
        $backoff = 1;
        $books = ['live' => [], 'prematch' => [], 'greyhounds' => [], 'horse_prematch' => []];
        $pendingChanges = ['live' => [], 'prematch' => [], 'greyhounds' => [], 'horse_prematch' => []];

        while (true) {
            $socket = null;
            $flushTimer = null;
            $transportTimer = null;
            $nextFlushAt = 0.0;
            $connectedAt = null;

            try {
                foreach (['live', 'prematch', 'greyhounds', 'horse_prematch'] as $racingFeed) {
                    Cache::store('redis')->put('Betfair:racing:feed:'.$racingFeed, ['state' => 'waiting', 'at' => null], 86400);
                }
                $socket = connect(new WebsocketHandshake('wss://betfair-odds.com/betfair/v1/stream'));
                $connectedAt = microtime(true);
                $this->connectionStartedAt = $connectedAt;
                $this->lastHealthHeartbeat = 0;
                $transportTimer = EventLoop::repeat(5, fn () => $this->recordSocketHealth($socket));
                $books = ['live' => [], 'prematch' => [], 'greyhounds' => [], 'horse_prematch' => []];
                $this->feedSequences = [];
                $this->horseFrameDiagnostics = [];
                $this->lastHorseDiagnosticsWrite = 0;
                $snapshotStarted = ['live' => false, 'prematch' => false, 'greyhounds' => false, 'horse_prematch' => false];
                $snapshotChanges = ['live' => [], 'prematch' => [], 'greyhounds' => [], 'horse_prematch' => []];

                $socket->sendText(json_encode([
                    'action' => 'authenticate',
                    'apiKey' => $key,
                ], JSON_THROW_ON_ERROR));

                $this->info('Connected to Betfair Odds WebSocket; authenticating.');

                foreach ($socket as $message) {
                    unset($frame, $changedEvents, $event, $eventDelta, $rows, $row, $race);
                    $frame = json_decode($message->buffer(), true);

                    if (! is_array($frame)) {
                        continue;
                    }

                    if (! $this->recordRacingFeedHealth($frame)) {
                        continue;
                    }

                    $type = $frame['type'] ?? null;

                    if ($type === 'authenticated') {
                        if (($frame['ws_addon'] ?? false) !== true) {
                            throw new \RuntimeException('Betfair WebSocket add-on is inactive.');
                        }

                        $socket->sendText(json_encode([
                            'action' => 'subscribe',
                            'feeds' => ['live', 'prematch', 'greyhounds', 'horse_prematch'],
                            'sports' => ['soccer', 'cricket', 'ice hockey', 'american football', 'baseball', 'basketball', 'tennis', 'greyhounds', 'horse_racing'],
                            'mode' => 'delta',
                        ], JSON_THROW_ON_ERROR));

                        $this->info('Authenticated; subscribed to live, prematch, greyhounds and horse racing feeds in delta mode.');

                        continue;
                    }

                    if ($type === 'ping') {
                        $socket->sendText(json_encode(['action' => 'pong'], JSON_THROW_ON_ERROR));

                        continue;
                    }

                    if ($type === 'error') {
                        $isDuplicateConnection = ($frame['code'] ?? null) === 'too_many_connections';
                        Log::log($isDuplicateConnection ? 'warning' : 'error', 'Betfair Odds WebSocket error', [
                            'code' => $frame['code'] ?? null,
                            'message' => $frame['message'] ?? null,
                            'feed' => $frame['feed'] ?? null,
                        ]);
                        $this->error('Betfair WebSocket error: '.($frame['code'] ?? 'unknown'));

                        if ($isDuplicateConnection) {
                            throw new \RuntimeException('Betfair API rejected a duplicate WebSocket connection.');
                        }

                        continue;
                    }

                    if ($type === 'stale') {
                        Log::warning('Betfair Odds feed staleness changed', [
                            'feed' => $frame['feed'] ?? null,
                            'stale' => $frame['stale'] ?? null,
                        ]);

                        continue;
                    }

                    if ($type === 'subscribed') {
                        $this->info('Subscribed to '.($frame['feed'] ?? 'unknown').' odds feed.');

                        continue;
                    }

                    $feed = $frame['feed'] ?? null;
                    if (! isset($books[$feed])) {
                        continue;
                    }
                    $changedEvents = [];

                    if ($type === 'snapshot') {
                        if (! $snapshotStarted[$feed]) {
                            $books[$feed] = [];
                            $snapshotChanges[$feed] = [];
                            $snapshotStarted[$feed] = true;
                        }

                        $snapshotCount = 0;
                        foreach (($frame['liveMap'] ?? []) as $eventId => $event) {
                            if (! is_array($event)) {
                                continue;
                            }

                            $books[$feed][(string) $eventId] = BetfairOrderBook::fromArray($event);
                            $snapshotChanges[$feed][(string) $eventId] = $books[$feed][(string) $eventId];
                            if (++$snapshotCount % 25 === 0) {
                                delay(0.001);
                            }
                        }

                        if (array_key_exists('final', $frame) && $frame['final'] !== true) {
                            continue;
                        }

                        $changedEvents = $snapshotChanges[$feed];
                        $snapshotChanges[$feed] = [];
                        $snapshotStarted[$feed] = false;
                        if (in_array($feed, ['greyhounds', 'horse_prematch'], true) && ($frame['meta']['stale'] ?? false) === false) {
                            $changedEvents += $this->missingSnapshotEvents($feed, $books[$feed]);
                        }
                    } elseif ($type === 'update') {
                        foreach (($frame['changed'] ?? []) as $eventId => $event) {
                            if (! is_array($event)) {
                                continue;
                            }

                            $books[$feed][(string) $eventId] = BetfairOrderBook::fromArray($event);
                            $changedEvents[(string) $eventId] = $event;
                        }
                    } elseif ($type === 'delta') {
                        foreach (($frame['events'] ?? []) as $eventId => $eventDelta) {
                            if (! is_array($eventDelta)) {
                                continue;
                            }

                            $eventId = (string) $eventId;
                            $event = ($eventDelta['new'] ?? false) === true
                                ? ($eventDelta['head'] ?? [])
                                : (($books[$feed][$eventId] ?? null)?->toArray() ?? []);

                            if (isset($eventDelta['head']) && is_array($eventDelta['head'])) {
                                $event = array_replace($event, $eventDelta['head']);
                            }

                            $rows = [];
                            foreach (($event['markets'] ?? []) as $row) {
                                if (is_array($row)) {
                                    $rows[$this->rowKey($row)] = $row;
                                }
                            }
                            foreach (($eventDelta['rows'] ?? []) as $row) {
                                if (is_array($row)) {
                                    if (isset($eventDelta['status'])) {
                                        $row['market_status'] = $eventDelta['status'];
                                    }
                                    $rows[$this->rowKey($row)] = $row;
                                }
                            }
                            foreach (($eventDelta['removedRows'] ?? []) as $removedRow) {
                                unset($rows[(string) $removedRow]);
                            }

                            $event['markets'] = array_values($rows);
                            if (in_array($feed, ['greyhounds', 'horse_prematch'], true) && ($eventDelta['status'] ?? null) !== null) {
                                $event['status'] = $eventDelta['status'];
                                if (array_any($eventDelta['rows'] ?? [], static fn (array $row): bool => (string) ($row['marketId'] ?? '') === $eventId)
                                    || array_any($eventDelta['removedRows'] ?? [], static fn (string $row): bool => str_starts_with($row, $eventId.' '))) {
                                    $event['win_market_status'] = $eventDelta['status'];
                                }
                            }
                            $books[$feed][$eventId] = BetfairOrderBook::fromArray($event);
                            $changedEvents[$eventId] = $event;
                        }
                    } else {
                        continue;
                    }

                    foreach (($frame['removed'] ?? []) as $removedEventId) {
                        unset($books[$feed][(string) $removedEventId]);
                        if (in_array($feed, ['greyhounds', 'horse_prematch'], true)) {
                            $changedEvents[(string) $removedEventId] = ['removed' => true];
                        }
                    }

                    if ($changedEvents === []) {
                        continue;
                    }

                    unset($frame, $event);
                    $this->bufferChangedEvents($changedEvents, $pendingChanges, $feed, $connectedAt);

                    if ($flushTimer === null) {
                        $flushTimer = EventLoop::repeat(0.25, function (string $callbackId) use (&$flushTimer, &$pendingChanges, &$nextFlushAt, &$books): void {
                            if ($flushTimer !== $callbackId || $this->dispatchingPendingChanges || microtime(true) < $nextFlushAt) {
                                return;
                            }

                            try {
                                $this->dispatchPendingChanges($pendingChanges);
                            } catch (Throwable $e) {
                                Log::error('Betfair Odds pending update processing failed; the WebSocket remains connected.', [
                                    'exception' => $e::class,
                                    'message' => $e->getMessage(),
                                ]);
                            }

                            if ($flushTimer !== $callbackId) {
                                return;
                            }

                            reportSportsListenerMemory('betfair', fn (): array => $this->orderBookMemoryContext($books, $pendingChanges));

                            if ($pendingChanges['live'] === [] && $pendingChanges['prematch'] === [] && ($pendingChanges['greyhounds'] ?? []) === [] && ($pendingChanges['horse_prematch'] ?? []) === []) {
                                $this->cancelFlushTimer($flushTimer, $callbackId);
                            } else {
                                $nextFlushAt = microtime(true) + 2;
                            }
                        });
                    }
                    unset($frame, $message, $changedEvents, $event, $eventDelta, $rows, $row, $race);
                }
                $close = $socket->getCloseInfo();
                Log::warning('Betfair Odds WebSocket closed', [
                    'code' => $close->getCode(), 'reason' => mb_substr($close->getReason(), 0, 250),
                    'by_peer' => $close->isByPeer(), 'connected_seconds' => round(microtime(true) - $connectedAt, 1),
                    'last_read_at' => $socket->getTimestamp(WebsocketTimestamp::LastRead),
                ]);
                $this->warn('Betfair WebSocket closed with code '.$close->getCode().'; reconnecting.');
            } catch (Throwable $e) {
                $isDuplicateConnection = str_contains($e->getMessage(), 'duplicate WebSocket connection');
                $isAddonInactive = $e->getMessage() === 'Betfair WebSocket add-on is inactive.';
                if ($isAddonInactive) {
                    $backoff = 300;
                } elseif ($connectedAt !== null && microtime(true) - $connectedAt >= 60) {
                    $backoff = 1;
                }
                Log::log($isDuplicateConnection || $isAddonInactive ? 'warning' : 'error', 'Betfair Odds WebSocket disconnected', [
                    'message' => $e->getMessage(),
                    'retry_in_seconds' => $backoff,
                ]);
                $this->error('Betfair Odds WebSocket disconnected: '.$e->getMessage());
            } finally {
                if ($transportTimer !== null) {
                    EventLoop::cancel($transportTimer);
                }
                Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'disconnected', 'at' => time()], 86400);
                $this->cancelFlushTimer($flushTimer);

                try {
                    $socket?->close();
                } catch (Throwable $e) {
                    Log::warning('Betfair Odds WebSocket close before reconnect failed.', [
                        'message' => $e->getMessage(),
                    ]);
                } finally {
                    $socket = null;
                }

                try {
                    $this->dispatchPendingChanges($pendingChanges);
                } catch (Throwable $e) {
                    Log::error('Betfair Odds pending update processing during reconnect failed.', [
                        'exception' => $e::class,
                        'message' => $e->getMessage(),
                    ]);
                }
                unset($books, $snapshotChanges, $frame, $message, $changedEvents, $event, $eventDelta, $rows, $row, $race);
            }

            delay($backoff);
            $backoff = min($backoff * 2, 30);
        }
    }

    private function recordSocketHealth(WebsocketConnection $socket): void
    {
        try {
            if ($socket->isClosed()) {
                return;
            }
            $lastRead = $socket->getTimestamp(WebsocketTimestamp::LastRead);
            $now = microtime(true);
            $lastActivity = is_finite($lastRead) && $lastRead > 0 ? $lastRead : $this->connectionStartedAt;
            if ($lastActivity > 0 && $now - $lastActivity > 75) {
                Log::warning('Betfair Odds socket stopped receiving frames; reconnecting.', ['idle_seconds' => round($now - $lastActivity, 1)]);
                $socket->close(WebsocketCloseCode::GOING_AWAY, 'No incoming frames for 75 seconds');

                return;
            }
            if (! is_finite($lastRead) || $lastRead <= 0) {
                return;
            }
            $this->recordConnectionHeartbeat($lastRead);
        } catch (Throwable $error) {
            Log::warning('Betfair transport health check failed; receiver remains active.', ['exception' => $error::class]);
        }
    }

    private function recordConnectionHeartbeat(float $receivedAt): void
    {
        if ($receivedAt - $this->lastHealthHeartbeat < 5) {
            return;
        }
        Cache::store('redis')->put('Betfair:racing:connection', ['state' => 'connected', 'at' => (int) $receivedAt, 'session' => $this->connectionStartedAt], 86400);
        $this->lastHealthHeartbeat = $receivedAt;
    }

    /** @param array<string, mixed> $frame */
    private function recordRacingFeedHealth(array $frame): bool
    {
        $this->recordConnectionHeartbeat(microtime(true));
        $feed = $frame['feed'] ?? null;
        $type = $frame['type'] ?? '';
        if ($feed !== null && in_array($type, ['snapshot', 'delta', 'update'], true) && isset($frame['meta']['seq'])) {
            $previous = $this->feedSequences[$feed] ?? null;
            $sequence = [(int) $frame['meta']['seq'], (int) ($frame['meta']['delta_seq'] ?? ($type === 'update' && (int) $frame['meta']['seq'] === ($previous[0] ?? null) ? $previous[1] : 0))];
            if ($previous !== null && ($sequence < $previous || ($sequence === $previous && $type !== 'snapshot' && isset($frame['meta']['delta_seq'])))) {
                if ($sequence === $previous && array_key_exists('stale', $frame['meta']) && in_array($feed, ['live', 'prematch', 'greyhounds', 'horse_prematch'], true)) {
                    Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => $frame['meta']['stale'] ? 'stale' : 'live', 'at' => time()], 86400);
                }

                $this->recordHorseFrameDiagnostics($frame, $sequence < $previous ? 'older_sequence' : 'duplicate_sequence');

                return false;
            }
            $this->feedSequences[$feed] = $sequence;
        }
        if (! in_array($feed, ['live', 'prematch', 'greyhounds', 'horse_prematch'], true)) {
            return true;
        }
        if ($type === 'stale') {
            $state = ($frame['stale'] ?? true) ? 'stale' : 'live';
        } elseif ($type === 'error') {
            $state = 'unavailable';
        } elseif (in_array($type, ['snapshot', 'delta', 'update'], true)) {
            $state = ($frame['meta']['stale'] ?? false) ? 'stale' : 'live';
        } else {
            return true;
        }
        Cache::store('redis')->put('Betfair:racing:feed:'.$feed, ['state' => $state, 'at' => time()], 86400);
        $this->recordHorseFrameDiagnostics($frame, 'accepted');

        return true;
    }

    /** @param array<string, mixed> $frame */
    private function recordHorseFrameDiagnostics(array $frame, string $decision): void
    {
        if (($frame['feed'] ?? '') !== 'horse_prematch' || ! in_array($frame['type'] ?? '', ['snapshot', 'delta', 'update'], true)) {
            return;
        }
        $now = microtime(true);
        $previousDecision = $this->horseFrameDiagnostics['last_decision'] ?? null;
        $counts = $this->horseFrameDiagnostics['decisions'] ?? [];
        $counts[$decision] = ($counts[$decision] ?? 0) + 1;
        $types = $this->horseFrameDiagnostics['types'] ?? [];
        $types[$frame['type']] = ($types[$frame['type']] ?? 0) + 1;
        $this->horseFrameDiagnostics = [
            'session' => $this->connectionStartedAt, 'last_received_at' => $now,
            'last_accepted_at' => $decision === 'accepted' ? $now : ($this->horseFrameDiagnostics['last_accepted_at'] ?? null),
            'last_decision' => $decision, 'decisions' => $counts, 'types' => $types,
            'seq' => $frame['meta']['seq'] ?? null, 'delta_seq' => $frame['meta']['delta_seq'] ?? null,
            'provider_received_at' => $frame['meta']['receivedAt'] ?? null,
            'provider_stale' => $frame['meta']['stale'] ?? null, 'provider_age_ms' => $frame['meta']['age_ms'] ?? null,
            'events' => count($frame['events'] ?? $frame['changed'] ?? $frame['liveMap'] ?? []),
        ];
        if ($now - $this->lastHorseDiagnosticsWrite >= 5 || $decision !== $previousDecision) {
            Cache::store('redis')->put('Betfair:racing:frames:horse_prematch', $this->horseFrameDiagnostics, 86400);
            $this->lastHorseDiagnosticsWrite = $now;
        }
    }

    /**
     * @param  array<string, array<string|int, BetfairOrderBook>>  $books
     * @param  array<string, array<string|int, array<string, mixed>>>  $pending
     * @return array<string, array{events: int, compact_events: int, pending_events: int}>
     */
    private function orderBookMemoryContext(array $books, array $pending): array
    {
        $context = [];
        foreach ($books as $feed => $events) {
            $context[$feed] = ['events' => count($events),
                'compact_events' => count(array_filter($events, static fn (BetfairOrderBook $book): bool => $book->isCompact())),
                'pending_events' => count($pending[$feed] ?? [])];
        }

        return $context;
    }

    /** @param array<string, array<string|int, array<string, mixed>>> $pendingChanges */
    private function dispatchPendingChanges(array &$pendingChanges): void
    {
        if ($this->dispatchingPendingChanges) {
            return;
        }
        $this->dispatchingPendingChanges = true;
        try {
            $this->persistPendingChanges($pendingChanges);
        } finally {
            $this->dispatchingPendingChanges = false;
        }
    }

    /**
     * Release snapshot books one at a time and journal bounded groups so heartbeat and signal
     * callbacks can run while a large snapshot is being accepted.
     *
     * @param  array<string|int, array<string, mixed>|BetfairOrderBook>  $changedEvents
     * @param  array<string, array<string|int, array<string, mixed>>>  $pendingChanges
     */
    private function bufferChangedEvents(array &$changedEvents, array &$pendingChanges, string $feed, float $connectedAt): void
    {
        $racing = in_array($feed, ['greyhounds', 'horse_prematch'], true);
        $count = 0;
        foreach ($changedEvents as $eventId => $book) {
            $event = $book instanceof BetfairOrderBook ? $book->toArray() : $book;
            $event['_liquidity_session'] = $connectedAt;
            $event['_liquidity_feed'] = $feed;
            $terminal = $racing && (($event['snapshot_missing'] ?? false) || ($event['removed'] ?? false)
                || in_array($event['win_market_status'] ?? $event['status'] ?? '', ['SUSPENDED', 'CLOSED'], true));
            if ($terminal && isset($pendingChanges[$feed][$eventId])) {
                try {
                    $this->dispatchPendingChanges($pendingChanges);
                } catch (Throwable $error) {
                    Log::warning('Betfair race status deferred until pending odds are recorded', ['exception' => $error::class]);
                }
            }
            if ($racing && isset($pendingChanges[$feed][$eventId])) {
                $pending = &$pendingChanges[$feed][$eventId];
                while (isset($pending['_next_event'])) {
                    $pending = &$pending['_next_event'];
                }
                if ($terminal || ($pending['snapshot_missing'] ?? false) || ($pending['removed'] ?? false)
                    || in_array($pending['win_market_status'] ?? $pending['status'] ?? '', ['SUSPENDED', 'CLOSED'], true)) {
                    $pending = &$pending['_next_event'];
                }
                $pending = $this->bufferOddsEvent($pending ?? [], $event, microtime(true));
                unset($pending);
            } else {
                $pendingChanges[$feed][$eventId] = $this->bufferOddsEvent($pendingChanges[$feed][$eventId] ?? [], $event, microtime(true));
            }
            unset($changedEvents[$eventId], $book, $event);
            if (++$count % 25 === 0) {
                try {
                    $this->dispatchPendingChanges($pendingChanges);
                } catch (Throwable $error) {
                    Log::warning('Betfair snapshot journal deferred; observations retained.', ['feed' => $feed, 'exception' => $error::class]);
                }
                delay(0.001);
            }
        }
    }

    /**
     * Snapshot membership needs identities, not the complete racing catalog and runner books.
     *
     * @param  array<string|int, BetfairOrderBook>  $books
     * @return array<string|int, array<string, bool>>
     */
    private function missingSnapshotEvents(string $feed, array $books): array
    {
        $cacheKey = $feed === 'greyhounds' ? 'Greyhounds:matches' : 'HorseRacing:matches';
        $cache = sportsMatchRecordCache($cacheKey);
        $races = $cache !== null ? $cache->identities()
            : DB::table($feed === 'greyhounds' ? 'greyhounds_matches' : 'horse_racing_matches')
                ->select(['id', 'betfair_match_id', 'result_status'])->where('result_status', '!=', 'Finished')->lazyById(25);
        $missing = [];
        $count = 0;
        foreach ($races as $race) {
            $race = (array) $race;
            $id = (string) ($race['betfair_match_id'] ?? '');
            if ($id !== '' && ($race['result_status'] ?? '') !== 'Finished' && ! isset($books[$id])) {
                $missing[$id] = $feed === 'horse_prematch' ? ['snapshot_missing' => true] : ['removed' => true];
            }
            if (++$count % 25 === 0) {
                delay(0.001);
            }
        }

        return $missing;
    }

    private function cancelFlushTimer(?string &$timer, ?string $callbackId = null): void
    {
        $callbackId ??= $timer;
        if ($callbackId === null) {
            return;
        }
        EventLoop::cancel($callbackId);
        if ($timer === $callbackId) {
            $timer = null;
        }
    }

    /** @param array<string, array<string|int, array<string, mixed>>> $pendingChanges */
    private function persistPendingChanges(array &$pendingChanges): void
    {
        foreach ($pendingChanges as $feed => $events) {
            $groups = [];
            foreach ($events as $id => $event) {
                $sport = match ($feed) {
                    'horse_prematch' => 'horseracing',
                    'greyhounds' => 'greyhounds',
                    default => str_replace(' ', '', strtolower((string) ($event['sport'] ?? 'soccer'))),
                };
                $sport = $sport === 'soccer' ? 'football' : $sport;
                if (in_array($sport, MarketActivityStream::SPORTS, true)) {
                    $groups[$sport][$id] = $event;
                } else {
                    unset($pendingChanges[$feed][$id]);
                }
            }
            foreach ($groups as $sport => $entries) {
                try {
                    $inbox = app(BetfairOddsInbox::class);
                    $sequence = (int) Redis::incr('Betfair:processing:sequence');
                    $written = 0;
                    foreach ($entries as $id => $event) {
                        $event = $pendingChanges[$feed][$id] ?? $event;
                        $inbox->append($sport, $feed, (string) $id, $event, $sequence, (float) ($event['_received_at'] ?? microtime(true)));
                        if (($pendingChanges[$feed][$id] ?? null) === $event) {
                            unset($pendingChanges[$feed][$id]);
                        }
                        if (++$written % 25 === 0) {
                            delay(0.001);
                        }
                    }
                    DrainBetfairOdds::dispatch($sport);
                } catch (Throwable $error) {
                    if (Cache::store('redis')->add('Betfair:inbox-warning:'.$sport, true, 30)) {
                        Log::error('Betfair delivery journal failed; unpersisted updates retained.', ['sport' => $sport, 'exception' => $error::class]);
                    }
                    throw $error;
                }
            }
        }
    }

    /**
     * Runs in the sport's dedicated worker, never in the provider socket callback.
     *
     * @param  array<string|int, array<string, mixed>>  $events
     * @return array<string|int, array<string, mixed>>
     */
    public function processQueuedChanges(string $feed, array $events): array
    {
        $this->processingPhases = [];
        $pending = [$feed => $events];
        do {
            $before = $pending[$feed];
            if ($this->flushPendingChanges($pending, true)) {
                Event::dispatch(new FootballSportsScoreUpdated);
            }
        } while (($pending[$feed] ?? []) !== [] && $pending[$feed] !== $before);

        return $pending[$feed] ?? [];
    }

    /** @var array<string, float> */
    private array $processingPhases = [];

    /** @return array<string, float> */
    public function processingPhases(): array
    {
        return $this->processingPhases;
    }

    private function recordProcessingPhase(string $phase, float $startedAt): void
    {
        $this->processingPhases[$phase] = round(($this->processingPhases[$phase] ?? 0) + (microtime(true) - $startedAt) * 1000, 1);
    }

    private function flushPendingChanges(array &$pendingChanges, bool $isolated = false): bool
    {
        $updated = false;
        $busySports = [];

        foreach (['live' => true, 'prematch' => false, 'greyhounds' => false, 'horse_prematch' => false] as $feed => $isLive) {
            if (($pendingChanges[$feed] ?? []) === []) {
                continue;
            }

            $events = $pendingChanges[$feed];
            $followingEvents = [];
            foreach ($events as $eventId => &$event) {
                if (isset($event['_next_event'])) {
                    $followingEvents[$eventId] = $event['_next_event'];
                }
                unset($event['_next_event']);
                foreach ($event['markets'] ?? [] as $index => $runner) {
                    $updates = $event['_odds_updates'][$this->rowKey($runner)] ?? [];
                    if ($updates !== []) {
                        $event['markets'][$index]['_odds_updates'] = $updates;
                    }
                }
                unset($event['_odds_updates']);
            }
            unset($event);
            try {
                if ($feed === 'greyhounds' || $feed === 'horse_prematch') {
                    [$controller, $eventClass] = $feed === 'greyhounds'
                        ? [GreyhoundsSyncController::class, GreyhoundsSportsScoreUpdated::class]
                        : [HorseRacingSyncController::class, HorseRacingSportsScoreUpdated::class];
                    try {
                        $changed = $feed === 'horse_prematch' && $isolated
                            ? app($controller)->mergeBetfairWebSocketData($events, deferIfBusy: true, deferPersistence: true)
                            : app($controller)->mergeBetfairWebSocketData($events, deferIfBusy: true);
                    } catch (LockTimeoutException) {
                        continue;
                    }
                    if ($changed === null) {
                        continue;
                    }
                    if ($changed) {
                        try {
                            Event::dispatch(new $eventClass);
                            $this->publishMarketActivity($feed === 'greyhounds' ? 'Greyhounds' : 'HorseRacing', $events);
                        } catch (Throwable $e) {
                            Log::warning('Racing odds refresh broadcast failed', ['feed' => $feed, 'exception' => $e::class]);
                        }
                    }
                    $pendingChanges[$feed] = $followingEvents;

                    continue;
                }
                $eventsBySport = [];
                foreach ($events as $eventId => $event) {
                    $eventsBySport[strtolower((string) ($event['sport'] ?? 'soccer'))][$eventId] = $event;
                }
                $deferred = [];
                foreach ([
                    'cricket' => [CricketSyncController::class, CricketSportsScoreUpdated::class],
                    'ice hockey' => [IceHockeySyncController::class, IceHockeySportsScoreUpdated::class],
                    'american football' => [AmericanFootballSyncController::class, AmericanFootballSportsScoreUpdated::class],
                    'baseball' => [BaseballSyncController::class, BaseballSportsScoreUpdated::class],
                    'basketball' => [BasketballSyncController::class, BasketballSportsScoreUpdated::class],
                    'tennis' => [TennisSyncController::class, TennisSportsScoreUpdated::class],
                ] as $sport => [$controller, $eventClass]) {
                    if (empty($eventsBySport[$sport])) {
                        continue;
                    }
                    try {
                        $changed = isset($busySports[$sport]) ? null : app($controller)->mergeBetfairWebSocketData($eventsBySport[$sport], $isLive, true);
                    } catch (LockTimeoutException) {
                        $changed = null;
                    }
                    if ($changed === null) {
                        $busySports[$sport] = true;
                        $deferred += array_intersect_key($pendingChanges[$feed], $eventsBySport[$sport]);

                        continue;
                    }
                    if ($changed) {
                        try {
                            Event::dispatch(new $eventClass);
                            if (! $isLive) {
                                $this->publishMarketActivity(array_search(str_replace(' ', '', $sport), MarketActivityStream::SPORTS, true), $eventsBySport[$sport]);
                            }
                        } catch (Throwable $e) {
                            Log::warning('Sports odds refresh broadcast failed', ['sport' => $sport, 'exception' => $e::class]);
                        }
                    }
                }
                $footballEvents = $eventsBySport['soccer'] ?? [];
                $remaining = $deferred + $followingEvents;
                $pendingChanges[$feed] = array_intersect_key($pendingChanges[$feed], $footballEvents) + $remaining;
                $feedUpdated = $footballEvents === [] ? false : withRedisLock(
                    'Football:matches',
                    fn (): bool => $this->updateFootballCache($footballEvents, $isLive),
                    0
                );
                if ($feedUpdated === null) {
                    continue;
                }
                if ($feedUpdated && ! $isLive) {
                    $this->publishMarketActivity('Football', $footballEvents);
                }
            } finally {
                unset($events, $eventsBySport, $footballEvents, $deferred, $event, $runner, $updates);
                foreach (['Football', 'Tennis', 'Basketball', ...array_keys(SportsMatchCache::SPORTS)] as $prefix) {
                    sportsMatchRecordCache($prefix.':matches', activeOnly: false)?->releaseReadSnapshot();
                }
            }

            $pendingChanges[$feed] = $remaining;
            unset($remaining);
            $updated = $feedUpdated || $updated;
        }

        return $updated;
    }

    /** @param array<string|int, array<string, mixed>> $events */
    private function publishMarketActivity(string $prefix, array $events): void
    {
        try {
            app(MarketActivityStream::class)->publish($prefix, $events);
        } catch (Throwable $error) {
            Log::warning('Market activity stream publish failed; refresh recovery remains available.', ['sport' => $prefix, 'exception' => $error::class]);
        }
    }

    /**
     * Keep every received quote while cache writes remain batched.
     *
     * @param  array<string, mixed>  $pending
     * @param  array<string, mixed>  $event
     * @return array<string, mixed>
     */
    private function bufferOddsEvent(array $pending, array $event, float $receivedAt): array
    {
        $updates = $pending['_odds_updates'] ?? [];
        $members = [];
        foreach ($event['markets'] ?? [] as $runner) {
            $members[($runner['marketId'] ?? '').'_'.($runner['marketType'] ?? '')][] = $this->rowKey($runner);
        }
        foreach ($members as &$selections) {
            sort($selections, SORT_STRING);
            $selections = hash('xxh3', implode('|', $selections));
        }
        unset($selections);
        foreach ($event['markets'] ?? [] as $index => $runner) {
            $runner['market_status'] ??= $event['win_market_status'] ?? $event['status'] ?? 'OPEN';
            $runner['liquidity_session'] = $event['_liquidity_session'] ?? 0;
            $runner['liquidity_feed'] = $event['_liquidity_feed'] ?? null;
            $runner['liquidity_book'] = $members[($runner['marketId'] ?? '').'_'.($runner['marketType'] ?? '')];
            $event['markets'][$index] = $runner;
            $key = $this->rowKey($runner);
            $quote = array_intersect_key($runner, array_flip(['backOdds', 'backSize', 'layOdds', 'laySize', 'matched', 'market_status', 'liquidity_session', 'liquidity_feed', 'liquidity_book']));
            $quote['matched'] = $runner['matched'] ?? null;
            $points = $updates[$key] ?? [];
            $last = $points !== [] ? $points[array_key_last($points)] : null;
            unset($last['observed_at']);
            if ($last !== $quote) {
                $quote['observed_at'] = $receivedAt;
                $updates[$key][] = $quote;
            }
        }
        $event['_received_at'] = $pending['_received_at'] ?? $receivedAt;
        $event['_odds_updates'] = $updates;

        return $event;
    }

    private function rowKey(array $row): string
    {
        $handicap = (float) ($row['handicap'] ?? 0);
        $normalizedHandicap = rtrim(rtrim(number_format($handicap, 10, '.', ''), '0'), '.');

        return ($row['marketId'] ?? '').' '.($row['runnerId'] ?? '').' '.($normalizedHandicap === '-0' || $normalizedHandicap === '' ? '0' : $normalizedHandicap);
    }

    private function updateFootballCache(array $events, bool $isLive, ?array $index = null, bool $indexResolved = false): bool
    {
        if (! $indexResolved) {
            $startedAt = microtime(true);
            $cache = app(FootballMatchCache::class);
            $index = $cache->active() ? $cache->index(ordered: false) : getInRedis('Football:matches', fixtureIndex: true);
            $this->recordProcessingPhase('fixture_index_ms', $startedAt);
        }
        if (count($events) > 25) {
            $updated = false;
            foreach (array_chunk($events, 25, preserve_keys: true) as $batch) {
                $updated = $this->updateFootballCache($batch, $isLive, $index, true) || $updated;
            }

            return $updated;
        }

        $startedAt = microtime(true);
        if ($index !== null) {
            $candidates = array_filter($index['matches'], static fn (array $match): bool => ($match['result_status'] ?? '') !== 'Finished'
                && isset($events[(string) ($match['betfair_match_id'] ?? '')]));
            $matches = $candidates === [] ? [] : getInRedis('Football:matches', readOnly: true, snapshot: $index, matchKeys: array_keys($candidates));
            if ($matches === null) {
                throw new \RuntimeException('Football fixture index changed during Betfair odds update.');
            }
        } else {
            $matches = getInRedis('Football:matches') ?? [];
        }
        $this->recordProcessingPhase('record_read_ms', $startedAt);
        $startedAt = microtime(true);
        $existingMatches = $matches;
        $databaseOnly = [];
        $visibleEventIds = array_column(array_filter($matches, static fn (array $match): bool => ($match['result_status'] ?? '') !== 'Finished'
            && filled($match['betfair_match_id'] ?? null)), 'betfair_match_id');
        $unmatchedEventIds = array_diff(array_map('strval', array_keys($events)), array_map('strval', $visibleEventIds));
        if ($unmatchedEventIds !== []) {
            $records = FootballMatch::query()->whereIn('betfair_match_id', $unmatchedEventIds)->where('data_sync_complete', false)
                ->where('result_status', '!=', 'Finished')->whereExists(function ($query): void {
                    $query->selectRaw('1')->from('pinnacle_betfair_events')->where('sport', 'soccer')
                        ->whereColumn('betfair_event_id', 'football_matches.betfair_match_id');
                })->get();
            foreach ($records as $record) {
                $matches[$record->unique_key] = array_replace($record->payload, [
                    'unique_key' => $record->unique_key, 'betfair_match_id' => $record->betfair_match_id,
                    'sportsApiPro_match_id' => $record->sports_api_pro_match_id, 'team1' => $record->team1, 'team2' => $record->team2,
                    'tournament' => $record->tournament, 'timestamp' => $record->start_timestamp,
                    'result_status' => $record->result_status, 'data_sync_complete' => false,
                ]);
                $databaseOnly[$record->unique_key] = true;
            }
        }

        $matchKeys = [];
        foreach ($matches as $matchKey => $match) {
            if (
                ($match['result_status'] ?? null) !== 'Finished'
                && filled($match['betfair_match_id'] ?? null)
            ) {
                $eventId = (string) $match['betfair_match_id'];
                $existingKey = $matchKeys[$eventId] ?? null;
                if ($existingKey === null || ! ($matches[$existingKey]['data_sync_complete'] ?? false) || ($match['data_sync_complete'] ?? false)) {
                    $matchKeys[$eventId] = $matchKey;
                }
            }
        }

        $this->recordProcessingPhase('database_lookup_ms', $startedAt);
        $startedAt = microtime(true);
        $supportedMarkets = [
            'MATCH_ODDS', 'ALT_TOTAL_GOALS', 'OVER_UNDER_05', 'OVER_UNDER_15', 'OVER_UNDER_25', 'OVER_UNDER_35',
            'OVER_UNDER_45', 'OVER_UNDER_55', 'OVER_UNDER_65', 'OVER_UNDER_75', 'OVER_UNDER_85',
            'BOTH_TEAMS_TO_SCORE', 'CORRECT_SCORE', 'HALF_TIME', 'HALF_TIME_FULL_TIME',
            'DRAW_NO_BET', 'HALF_TIME_SCORE',
            'FIRST_HALF_BOTH_TEAMS_TO_SCORE', 'SECOND_HALF_BOTH_TEAMS_TO_SCORE', 'SECOND_HALF_MATCH_ODDS',
        ];
        $updated = false;
        $now = time();
        $changedMatches = [];
        $databaseMarkets = [];
        $missingMarketMatchKeys = [];

        foreach (array_keys($events) as $eventId) {
            $matchKey = $matchKeys[(string) $eventId] ?? null;
            if ($matchKey !== null && empty($matches[$matchKey]['markets'])) {
                $missingMarketMatchKeys[$matchKey] = true;
            }
        }

        if ($missingMarketMatchKeys !== []) {
            $databaseRows = FootballMarket::query()
                ->whereIn('football_match_unique_key', array_keys($missingMarketMatchKeys))
                ->get(['football_match_unique_key', 'payload']);

            foreach ($databaseRows as $databaseRow) {
                $payload = $databaseRow->payload;
                if (is_array($payload)) {
                    $databaseMarkets[$databaseRow->football_match_unique_key][] = $payload;
                }
            }
            unset($databaseRows, $databaseRow, $payload);
        }

        $this->recordProcessingPhase('database_market_read_ms', $startedAt);
        $startedAt = microtime(true);
        foreach ($events as $eventId => $event) {
            $matchKey = $matchKeys[(string) $eventId] ?? null;
            if (
                $matchKey === null
                || ($matches[$matchKey]['result_status'] ?? null) === 'Finished'
                || ! is_array($event['markets'] ?? null)
            ) {
                continue;
            }

            $previousMarkets = $matches[$matchKey]['markets'] ?? [];
            $storedMarkets = $databaseMarkets[$matchKey] ?? [];
            $marketLiquidity = [];

            foreach ($event['markets'] as $runner) {
                if (! in_array($runner['marketType'] ?? null, $supportedMarkets, true)
                    && ! preg_match('/^(?:FIRST_HALF_GOALS|SECOND_HALF_GOALS|OVER_UNDER)_\d{2,3}$/', $runner['marketType'] ?? '')) {
                    continue;
                }

                $marketKey = ($runner['marketId'] ?? '').'_'.($runner['marketType'] ?? '');
                $marketLiquidity[$marketKey] = ($marketLiquidity[$marketKey] ?? 0)
                    + (float) ($runner['backSize'] ?? 0)
                    + (float) ($runner['laySize'] ?? 0);
            }

            $updatedMarkets = [];
            foreach ($event['markets'] as $runner) {
                if (! in_array($runner['marketType'] ?? null, $supportedMarkets, true)
                    && ! preg_match('/^(?:FIRST_HALF_GOALS|SECOND_HALF_GOALS|OVER_UNDER)_\d{2,3}$/', $runner['marketType'] ?? '')) {
                    continue;
                }

                $marketKey = ($runner['marketId'] ?? '').'_'.($runner['marketType'] ?? '');
                $sortPriority = implode('|', [$runner['runnerId'] ?? $runner['runner'] ?? '', $runner['handicap'] ?? 0]);
                $previousRunner = $previousMarkets[$marketKey][$sortPriority] ?? [];

                if ($previousRunner === []) {
                    foreach ($previousMarkets as $previousMarketRunners) {
                        foreach (($previousMarketRunners ?? []) as $candidate) {
                            $sameRunner = (
                                isset($runner['runnerId'], $candidate['runnerId'])
                                && (string) $candidate['runnerId'] === (string) $runner['runnerId']
                            ) || strcasecmp((string) ($candidate['runner'] ?? ''), (string) ($runner['runner'] ?? '')) === 0;

                            if (
                                ($candidate['marketId'] ?? null) === ($runner['marketId'] ?? null)
                                && ($candidate['marketType'] ?? null) === ($runner['marketType'] ?? null)
                                && $sameRunner
                                && (float) ($candidate['handicap'] ?? 0) === (float) ($runner['handicap'] ?? 0)
                            ) {
                                $previousRunner = $candidate;
                                break 2;
                            }
                        }
                    }
                }

                if ($previousRunner === []) {
                    foreach ($storedMarkets as $candidate) {
                        $sameRunner = (
                            isset($runner['runnerId'], $candidate['runnerId'])
                            && (string) $candidate['runnerId'] === (string) $runner['runnerId']
                        ) || strcasecmp((string) ($candidate['runner'] ?? ''), (string) ($runner['runner'] ?? '')) === 0;

                        if (
                            ($candidate['marketId'] ?? null) === ($runner['marketId'] ?? null)
                                && ($candidate['marketType'] ?? null) === ($runner['marketType'] ?? null)
                            && $sameRunner
                            && (float) ($candidate['handicap'] ?? 0) === (float) ($runner['handicap'] ?? 0)
                        ) {
                            $previousRunner = $candidate;
                            break;
                        }
                    }
                }

                $previousRunner = prepareOddsMonitoring($previousRunner);
                $runner = updateOddsMonitoring($runner, $previousRunner, $now);
                $previousOdds = $runner['previousBackOdds'];
                $currentOdds = $runner['currentBackOdds'];
                $initialOdds = (float) ($runner['initialBackOdds'] ?? 0);

                if (! $isLive && $currentOdds > 0 && $initialOdds > 1) {
                    $baselineOdds = (float) ($previousRunner['prematch_drop_baseline_odds'] ?? 0);
                    if ($baselineOdds <= 0 && ($marketLiquidity[$marketKey] ?? 0) >= 1000) {
                        $baselineOdds = $initialOdds;
                    }

                    $runner['prematch_drop_baseline_odds'] = $baselineOdds ?: null;
                    $runner['prematch_drop_triggered'] = (bool) ($previousRunner['prematch_drop_triggered'] ?? false);
                    $runner['prematch_drop_detected_at'] = $previousRunner['prematch_drop_detected_at'] ?? null;

                    if ($baselineOdds > 0 && ! $runner['prematch_drop_triggered']) {
                        $previousDrop = (($baselineOdds - $previousOdds) / $baselineOdds) * 100;
                        $currentDrop = (($baselineOdds - $currentOdds) / $baselineOdds) * 100;
                        if ($previousDrop < 1 && $currentDrop >= 1) {
                            $runner['prematch_drop_triggered'] = true;
                            $runner['prematch_drop_detected_at'] = $now;
                        }
                    }

                    if (in_array($runner['marketType'], ['MATCH_ODDS', 'OVER_UNDER_15', 'OVER_UNDER_25', 'BOTH_TEAMS_TO_SCORE'], true)) {
                        $snapshots = array_values(array_filter(
                            $previousRunner['market_shock_snapshots'] ?? [],
                            static fn (array $snapshot): bool => (int) ($snapshot['timestamp'] ?? 0) >= ($now - 180)
                        ));
                        $shockDetectedAt = (int) ($previousRunner['market_shock_detected_at'] ?? 0);

                        if ($snapshots === []) {
                            $snapshots[] = ['timestamp' => $now, 'odds' => $previousOdds];
                        }

                        if ($previousOdds !== $currentOdds) {
                            $comparisonOdds = max(array_column($snapshots, 'odds'));
                            $requiredDrop = $comparisonOdds >= 1.20 && $comparisonOdds <= 1.99
                                ? 5
                                : ($comparisonOdds >= 2.00 && $comparisonOdds <= 3.99
                                    ? 8
                                    : ($comparisonOdds >= 4.00 && $comparisonOdds <= 20.00 ? 12 : null));
                            $shockDrop = $comparisonOdds > 0
                                ? (($comparisonOdds - $currentOdds) / $comparisonOdds) * 100
                                : 0;

                            if ($requiredDrop !== null && $shockDrop >= $requiredDrop && $shockDetectedAt < ($now - 1200)) {
                                $shockDetectedAt = $now;
                            }

                            $snapshots[] = ['timestamp' => $now, 'odds' => $currentOdds];
                        }

                        $runner['market_shock_snapshots'] = array_slice($snapshots, -7);
                        $runner['market_shock_detected_at'] = $shockDetectedAt ?: null;
                    }
                }

                $updatedMarkets[$marketKey][$sortPriority] = $runner;
            }

            if ($updatedMarkets === []) {
                continue;
            }

            $matches[$matchKey]['markets'] = $updatedMarkets;

            if (! $isLive) {
                $favoriteOdds = null;
                $favoriteRunner = null;
                $favoriteSide = null;

                foreach ($updatedMarkets as $marketRunners) {
                    foreach ($marketRunners as $runner) {
                        $runnerOdds = (float) ($runner['currentBackOdds'] ?? 0);
                        if (($runner['marketType'] ?? null) !== 'MATCH_ODDS' || $runnerOdds <= 0) {
                            continue;
                        }

                        if (strcasecmp((string) ($runner['runner'] ?? ''), (string) ($matches[$matchKey]['team1'] ?? '')) === 0 && ($favoriteOdds === null || $runnerOdds < $favoriteOdds)) {
                            $favoriteOdds = $runnerOdds;
                            $favoriteRunner = $runner['runner'];
                            $favoriteSide = 'home';
                        }

                        if (strcasecmp((string) ($runner['runner'] ?? ''), (string) ($matches[$matchKey]['team2'] ?? '')) === 0 && ($favoriteOdds === null || $runnerOdds < $favoriteOdds)) {
                            $favoriteOdds = $runnerOdds;
                            $favoriteRunner = $runner['runner'];
                            $favoriteSide = 'away';
                        }
                    }
                }

                $matches[$matchKey]['prematch_favorite_runner'] = $favoriteRunner;
                $matches[$matchKey]['prematch_favorite_odds'] = $favoriteOdds;
                $matches[$matchKey]['prematch_favorite_side'] = $favoriteSide;
            }

            $updated = true;
            $changedMatches[$matchKey] = $matches[$matchKey];
        }

        unset($databaseMarkets, $previousMarkets, $storedMarkets, $previousRunner, $runner, $updatedMarkets, $marketLiquidity, $snapshots);
        $this->recordProcessingPhase('quote_merge_ms', $startedAt);
        if ($updated) {
            $startedAt = microtime(true);
            app(FootballSyncController::class)->persistOddsSnapshots($changedMatches);
            $this->recordProcessingPhase('database_write_ms', $startedAt);
            $startedAt = microtime(true);
            $cacheChanges = array_diff_key($changedMatches, $databaseOnly);
            if ($cacheChanges !== []) {
                storeInRedis('Football:matches', $cacheChanges, 30, false, $existingMatches, replace: $index !== null, fixtureSnapshot: $index);
            }
            $this->recordProcessingPhase('redis_write_ms', $startedAt);
            $recordCache = app(FootballMatchCache::class);
            if ($cacheChanges !== [] && $recordCache->active() && method_exists($recordCache, 'writeMetrics')) {
                foreach ($recordCache->writeMetrics() as $phase => $value) {
                    $this->processingPhases['cache_'.$phase] = ($this->processingPhases['cache_'.$phase] ?? 0) + $value;
                }
            }
            unset($changedMatches);
        }

        return $updated;
    }
}
