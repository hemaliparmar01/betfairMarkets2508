<?php

namespace App\Services;

use FilesystemIterator;
use Generator;
use RuntimeException;

/** Durable, immutable deliveries shared by the receiver and the local sport workers. */
class BetfairOddsInbox
{
    private const MAX_DECODED_BYTES = 67108864;

    /** @var array<string, array<string, mixed>> */
    private array $sessionHealth = [];

    /** @param array<string, mixed> $event */
    public function append(string $sport, string $feed, string $id, array $event, int $sequence, float $receivedAt): void
    {
        $record = ['feed' => $feed, 'id' => $id, 'sequence' => $sequence, 'received_at' => $receivedAt,
            'latest_received_at' => $receivedAt, 'event' => $event];
        $json = json_encode($record, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        if (strlen($json) > self::MAX_DECODED_BYTES) {
            throw new RuntimeException('A single Betfair delivery exceeds the inbox safety limit.');
        }
        $payload = gzcompress($json, 1);
        if ($payload === false) {
            throw new RuntimeException('Cannot encode Betfair inbox delivery.');
        }
        $this->import($sport, $feed, $id, $sequence, $receivedAt, $payload, $this->recordSession($record));
    }

    public function import(string $sport, string $feed, string $id, int $sequence, float $receivedAt, string $payload, ?float $liquiditySession = null): void
    {
        $directory = $this->directory($sport).'/'.sprintf('%020d', $sequence).'-'.hash('sha256', $feed.'|'.$id);
        $this->mkdir(dirname($directory));
        if (is_file($directory.'/meta.json')) {
            app(BetfairInboxIndex::class)->published(dirname($directory), basename($directory));

            return;
        }
        $staging = dirname($directory).'/.incoming-'.bin2hex(random_bytes(12));
        $this->mkdir($staging);
        try {
            $this->write($staging.'/record.gz', $payload);
            $this->write($staging.'/meta.json', json_encode(['feed' => $feed, 'received_at' => $receivedAt, 'ready_at' => microtime(true), 'liquidity_session' => $liquiditySession], JSON_THROW_ON_ERROR));
            if (! rename($staging, $directory)) {
                throw new RuntimeException('Cannot publish Betfair inbox delivery.');
            }
            app(BetfairInboxIndex::class)->published(dirname($directory), basename($directory));
        } finally {
            if (is_dir($staging)) {
                $this->removeDirectory($staging);
            }
        }
    }

    /** @return array<string, mixed>|null */
    public function next(string $sport): ?array
    {
        return $this->nextBatch($sport, limit: 1)[0] ?? null;
    }

    public function quarantineRoot(): string
    {
        return rtrim(config('services.betfair_inbox_path', storage_path('app/betfair-odds-inbox')), '/').'-expired';
    }

    /** Atomically retire an old inbox without walking its millions of delivery files. */
    public function quarantine(string $sport): ?string
    {
        $directory = $this->directory($sport);
        if (! is_dir($directory)) {
            return null;
        }
        if (is_link($directory)) {
            throw new RuntimeException('Refusing to quarantine a symlinked inbox.');
        }
        $target = $this->quarantineTarget('reset', $sport);
        if (! rename($directory, $target)) {
            throw new RuntimeException('Cannot quarantine old Betfair inbox; original deliveries retained.');
        }
        $this->mkdir($directory);
        app(BetfairInboxIndex::class)->invalidate($directory);

        return $target;
    }

    /** @return array{examined: int, expired: int, applied: bool} */
    public function expireStale(string $sport, bool $apply, int $limit, float $deadline): array
    {
        $examined = 0;
        $expired = 0;
        if (! config('betfair_retention.enabled', false)) {
            return compact('examined', 'expired') + ['applied' => $apply];
        }
        do {
            $moved = 0;
            foreach ($this->ready($sport) as $directory) {
                if ($examined >= $limit || microtime(true) >= $deadline) {
                    break;
                }
                $examined++;
                if (! is_file($directory.'/meta.json')) {
                    app(BetfairInboxIndex::class)->forget($this->directory($sport), basename($directory));

                    continue;
                }
                $meta = json_decode(file_get_contents($directory.'/meta.json'), true, flags: JSON_THROW_ON_ERROR);
                if (! $this->stale($meta)) {
                    continue;
                }
                $expired++;
                if ($apply) {
                    $this->retireDelivery($sport, $directory);
                    $moved++;
                }
            }
        } while ($apply && $moved > 0 && $examined < $limit && microtime(true) < $deadline);

        return compact('examined', 'expired') + ['applied' => $apply];
    }

    /** @param array<string, mixed> $meta */
    private function stale(array $meta): bool
    {
        $received = $meta['received_at'] ?? null;

        return config('betfair_retention.enabled', false) && is_numeric($received) && is_finite((float) $received)
            && (float) $received < microtime(true) - max(30, (int) config('betfair_retention.pending_ttl_seconds', 300));
    }

    private function quarantineTarget(string $kind, string $sport): string
    {
        $root = $this->quarantineRoot();
        if (is_link($root)) {
            throw new RuntimeException('Refusing to use a symlinked Betfair quarantine.');
        }
        $this->mkdir($root);

        return $root.'/'.$kind.'-'.$sport.'-'.time().'-'.bin2hex(random_bytes(8));
    }

    private function retireDelivery(string $sport, string $directory): void
    {
        $target = $this->quarantineTarget('expired', $sport);
        if (! rename($directory, $target)) {
            throw new RuntimeException('Cannot retire stale Betfair delivery.');
        }
        app(BetfairInboxIndex::class)->acknowledged($this->directory($sport), basename($directory));
    }

    /** @return list<array<string, mixed>> */
    public function nextBatch(string $sport, int $limit = 25, bool $distinctSequences = false, bool $includePartialEvents = false, int $maxPayloadBytes = 8388608): array
    {
        $maxPayloadBytes = max(1, min(8388608, $maxPayloadBytes));
        $records = [];
        $bytes = 0;
        $examined = 0;
        $deadline = microtime(true) + 5;
        $this->sessionHealth = [];
        do {
            $advanced = false;
            foreach ($this->ready($sport) as $directory) {
                if (++$examined > 1000 || microtime(true) >= $deadline) {
                    break;
                }
                if (! $distinctSequences && $records !== [] && (int) substr(basename($directory), 0, 20) !== $records[0]['sequence']) {
                    break;
                }
                $feed = app(BetfairInboxIndex::class)->feed($this->directory($sport), $directory);
                if ($records !== [] && $feed !== null && $feed !== $records[0]['feed']) {
                    if ($distinctSequences) {
                        continue;
                    }
                    break;
                }
                $record = $this->readDelivery($sport, $directory);
                if ($record === null) {
                    $advanced = true;

                    continue;
                }
                if ($records !== [] && $record['feed'] !== $records[0]['feed']) {
                    if ($distinctSequences) {
                        continue;
                    }
                    break;
                }
                if ($records !== [] && ((! $includePartialEvents && ! $record['advance_cursor']) || in_array($record['id'], array_column($records, 'id'), true))) {
                    break;
                }
                $eventBytes = strlen(json_encode($record['event'], JSON_THROW_ON_ERROR));
                if ($records !== [] && $bytes + $eventBytes > $maxPayloadBytes) {
                    break;
                }
                $records[] = $record;
                $bytes += $eventBytes;
                if ((! $includePartialEvents && ! $record['advance_cursor']) || count($records) >= max(1, min(100, $limit)) || $bytes >= $maxPayloadBytes) {
                    break;
                }
            }

        } while ($records === [] && $advanced && $examined < 1000 && microtime(true) < $deadline);

        if ($records !== []) {
            $records[0]['batch_bytes'] = $bytes;
        }

        return $records;
    }

    /** @param array<string, mixed> $record */
    private function recordSession(array $record): ?float
    {
        $event = $record['event'] ?? [];
        $latest = null;
        do {
            $session = $event['_liquidity_session'] ?? null;
            if (! is_numeric($session) || ! is_finite((float) $session) || (float) $session <= 0) {
                return null;
            }
            $latest = max($latest ?? 0, (float) $session);
            $event = $event['_next_event'] ?? [];
        } while ($event !== []);

        return $latest;
    }

    private function superseded(string $sport, string $feed, mixed $session): bool
    {
        if (in_array($sport, ['horseracing', 'greyhounds'], true) || ! in_array($feed, ['prematch', 'live'], true)
            || ! is_numeric($session) || ! is_finite((float) $session) || (float) $session <= 0) {
            return false;
        }
        $health = $this->sessionHealth[$feed] ??= racingFeedHealth($feed);
        $current = $health['session'] ?? null;

        return $health['state'] === 'live' && is_numeric($current) && is_finite((float) $current)
            && (float) ($health['last_frame_at'] ?? 0) >= floor((float) $current)
            && (float) $session < (float) $current && ! BetfairFeedSession::matches($session, $current);
    }

    private function archiveSessionDelivery(string $sport, string $directory): void
    {
        $target = $this->quarantineTarget('superseded', $sport);
        if (! rename($directory, $target)) {
            throw new RuntimeException('Cannot archive superseded Betfair session; original delivery retained.');
        }
        app(BetfairInboxIndex::class)->acknowledged($this->directory($sport), basename($directory));
    }

    /** @return array<string, mixed>|null */
    private function readDelivery(string $sport, string $directory): ?array
    {
        if (! is_file($directory.'/meta.json')) {
            app(BetfairInboxIndex::class)->forget($this->directory($sport), basename($directory));

            return null;
        }
        $meta = json_decode(file_get_contents($directory.'/meta.json'), true, flags: JSON_THROW_ON_ERROR);
        if ($this->superseded($sport, (string) ($meta['feed'] ?? ''), $meta['liquidity_session'] ?? null)) {
            $this->archiveSessionDelivery($sport, $directory);

            return null;
        }
        if ($this->stale($meta)) {
            $this->retireDelivery($sport, $directory);

            return null;
        }
        $record = null;
        if (! is_numeric($meta['liquidity_session'] ?? null)) {
            $record = $this->decode(file_get_contents($directory.'/record.gz'));
            $session = $this->recordSession($record);
            if ($this->superseded($sport, (string) $record['feed'], $session)) {
                $this->archiveSessionDelivery($sport, $directory);

                return null;
            }
            if ($session !== null) {
                $meta['liquidity_session'] = $session;
                $this->write($directory.'/meta.json', json_encode($meta, JSON_THROW_ON_ERROR));
            }
        }
        $parts = $directory.'/parts';
        if (! is_dir($parts)) {
            $record ??= $this->decode(file_get_contents($directory.'/record.gz'));
            $limit = max(1, min(2048, (int) config('services.betfair_inbox_batch_observations', 256)));
            $count = 0;
            foreach ($this->chunks($record['event'], $limit, $record['received_at']) as $index => $event) {
                if ($count === 0) {
                    $this->mkdir($directory.'/preparing');
                }
                $path = $directory.'/preparing/'.sprintf('%08d', $index).'.gz';
                if (! is_file($path)) {
                    $part = $record;
                    $part['event'] = $event;
                    $this->write($path, gzcompress(json_encode($part, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION), 1));
                }
                $count++;
            }
            if ($count === 0) {
                throw new RuntimeException('Empty Betfair inbox delivery.');
            }
            if (! rename($directory.'/preparing', $parts)) {
                throw new RuntimeException('Cannot publish Betfair processing batches.');
            }
            unset($record, $part, $event);
            gc_mem_caches();
        }
        $files = glob($parts.'/*.gz') ?: [];
        sort($files, SORT_STRING);
        if ($files === []) {
            $this->removeDirectory($directory);
            app(BetfairInboxIndex::class)->acknowledged($this->directory($sport), basename($directory));

            return null;
        }
        $record = $this->decode(file_get_contents($files[0]));
        $record['receipt'] = $files[0];
        $record['advance_cursor'] = count($files) === 1;

        return $record;
    }

    public function acknowledge(string $sport, string $receipt): void
    {
        $root = $this->directory($sport).'/';
        if (! str_starts_with($receipt, $root) || ! preg_match('~^[0-9]{20}-[a-f0-9]{64}/parts/[0-9]{8}\.gz$~', substr($receipt, strlen($root)))) {
            throw new RuntimeException('Invalid Betfair inbox receipt.');
        }
        if (! is_dir(dirname($receipt, 2))) {
            return;
        }
        if (is_file($receipt) && ! unlink($receipt)) {
            throw new RuntimeException('Cannot acknowledge Betfair inbox delivery.');
        }
        $directory = dirname($receipt, 2);
        if ((glob($directory.'/parts/*.gz') ?: []) === []) {
            $this->removeDirectory($directory);
            app(BetfairInboxIndex::class)->acknowledged($this->directory($sport), basename($directory));
        } else {
            $meta = json_decode(file_get_contents($directory.'/meta.json'), true, flags: JSON_THROW_ON_ERROR);
            $meta['ready_at'] = microtime(true);
            $this->write($directory.'/meta.json', json_encode($meta, JSON_THROW_ON_ERROR));
            app(BetfairInboxIndex::class)->published($this->directory($sport), basename($directory));
        }
    }

    /** @return array{pending_events: int, compressed_bytes: int, oldest_ready_at: float|null} */
    public function status(string $sport): array
    {
        $events = [];
        $bytes = 0;
        $oldest = null;
        foreach ($this->directories($sport) as $directory) {
            $events[substr(basename($directory), 21)] = true;
            $json = @file_get_contents($directory.'/meta.json');
            if ($json === false) {
                continue;
            }
            $meta = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
            $oldest = $oldest === null ? (float) $meta['received_at'] : min($oldest, (float) $meta['received_at']);
            $files = is_dir($directory.'/parts') ? (glob($directory.'/parts/*.gz') ?: []) : [$directory.'/record.gz'];
            foreach ($files as $file) {
                $bytes += (int) @filesize($file);
            }
        }

        return ['pending_events' => count($events), 'compressed_bytes' => $bytes, 'oldest_ready_at' => $oldest];
    }

    public function discard(string $sport): void
    {
        foreach ($this->directories($sport) as $directory) {
            $this->removeDirectory($directory);
        }
    }

    public function hasPending(string $sport): bool
    {
        return $this->directories($sport)->valid();
    }

    /** @return list<string> */
    private function ready(string $sport): array
    {
        return app(BetfairInboxIndex::class)->ready($this->directory($sport));
    }

    /** @return Generator<int, string> */
    private function directories(string $sport): Generator
    {
        $root = $this->directory($sport);
        if (! is_dir($root)) {
            return;
        }
        foreach (new FilesystemIterator($root, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isDir() && ! $entry->isLink() && preg_match('/^[0-9]{20}-[a-f0-9]{64}$/', $entry->getFilename()) && is_file($entry->getPathname().'/meta.json')) {
                yield $entry->getPathname();
            }
        }
    }

    /** @param array<string, mixed> $event
     * @return Generator<int, array<string, mixed>>
     */
    private function chunks(array $event, int $limit, float $receivedAt): Generator
    {
        do {
            $next = $event['_next_event'] ?? null;
            unset($event['_next_event']);
            $updates = $event['_odds_updates'] ?? [];
            $rows = $event['markets'] ?? [];
            $rowIndexes = [];
            foreach ($rows as $index => $row) {
                $key = $this->rowKey($row);
                $rowIndexes[$key] = $index;
                if (! array_key_exists('_odds_updates', $event)) {
                    $updates[$key] = [array_intersect_key($row, array_flip(['backOdds', 'backSize', 'layOdds', 'laySize', 'matched', 'market_status', 'liquidity_session', 'liquidity_feed', 'liquidity_book'])) + ['matched' => $row['matched'] ?? null, 'observed_at' => $event['_received_at'] ?? $receivedAt]];
                }
                if (isset($updates[$key][0])) {
                    $rows[$index] = array_replace($row, array_diff_key($updates[$key][0], ['observed_at' => true]));
                }
            }
            $batch = [];
            $count = 0;
            foreach ($updates as $key => $points) {
                foreach ($points as $point) {
                    $batch[$key][] = $point;
                    if (isset($rowIndexes[$key])) {
                        $index = $rowIndexes[$key];
                        $rows[$index] = array_replace($rows[$index], array_diff_key($point, ['observed_at' => true]));
                    }
                    if (++$count >= $limit) {
                        yield array_replace($event, ['markets' => $rows, '_odds_updates' => $batch]);
                        $batch = [];
                        $count = 0;
                    }
                }
            }
            if ($count > 0 || $updates === []) {
                yield array_replace($event, ['markets' => $rows, '_odds_updates' => $batch]);
            }
            $event = $next;
        } while ($event !== null);
    }

    /** @param array<string, mixed> $row */
    private function rowKey(array $row): string
    {
        $handicap = rtrim(rtrim(number_format((float) ($row['handicap'] ?? 0), 10, '.', ''), '0'), '.');

        return ($row['marketId'] ?? '').' '.($row['runnerId'] ?? '').' '.($handicap === '-0' || $handicap === '' ? '0' : $handicap);
    }

    /** @return array<string, mixed> */
    private function decode(string $payload): array
    {
        $json = gzuncompress($payload, self::MAX_DECODED_BYTES);
        if ($json === false) {
            throw new RuntimeException('Corrupt Betfair inbox delivery; retained for recovery.');
        }

        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function directory(string $sport): string
    {
        if (! in_array($sport, MarketActivityStream::SPORTS, true)) {
            throw new RuntimeException('Unsupported Betfair inbox sport.');
        }

        return rtrim(config('services.betfair_inbox_path', storage_path('app/betfair-odds-inbox')), '/').'/'.$sport;
    }

    private function mkdir(string $path): void
    {
        if (! is_dir($path) && ! mkdir($path, 0770, true) && ! is_dir($path)) {
            throw new RuntimeException('Cannot create Betfair inbox directory.');
        }
    }

    private function write(string $path, string $contents): void
    {
        $temporary = tempnam(dirname($path), '.delivery-');
        if ($temporary === false) {
            throw new RuntimeException('Cannot prepare Betfair inbox delivery.');
        }
        try {
            if (file_put_contents($temporary, $contents) !== strlen($contents) || ! rename($temporary, $path)) {
                throw new RuntimeException('Cannot persist Betfair inbox delivery.');
            }
            chmod($path, 0660);
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }

    private function removeDirectory(string $directory): void
    {
        foreach (new FilesystemIterator($directory, FilesystemIterator::SKIP_DOTS) as $entry) {
            if ($entry->isDir() && ! $entry->isLink()) {
                $this->removeDirectory($entry->getPathname());
            } elseif (! unlink($entry->getPathname())) {
                throw new RuntimeException('Cannot remove acknowledged Betfair inbox file.');
            }
        }
        if (! rmdir($directory)) {
            throw new RuntimeException('Cannot remove acknowledged Betfair inbox directory.');
        }
    }
}
