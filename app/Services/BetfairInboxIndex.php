<?php

namespace App\Services;

use RuntimeException;
use SplMinHeap;

/** A disposable process-local index; delivery directories remain the durable source of truth. */
class BetfairInboxIndex
{
    private const JOURNAL_LIMIT = 8388608;

    /** @var array<string, array<string, mixed>> */
    private static array $states = [];

    public function invalidate(string $root): void
    {
        unset(self::$states[$root]);
    }

    public function published(string $root, string $name): void
    {
        $this->journal($root, '+'.$name);
    }

    public function acknowledged(string $root, string $name): void
    {
        $this->forget($root, $name);
        $this->journal($root, '-'.$name);
    }

    public function forget(string $root, string $name): void
    {
        if (isset(self::$states[$root])) {
            self::$states[$root]['removed'][$name] = true;
            self::$states[$root]['dirty'][substr($name, 21)] = true;
        }
    }

    public function feed(string $root, string $directory): ?string
    {
        $head = self::$states[$root]['heads'][substr(basename($directory), 21)] ?? null;

        return ($head['path'] ?? null) === $directory ? ($head['feed'] ?? null) : null;
    }

    /** @return list<string> */
    public function ready(string $root): array
    {
        if (! is_dir($root)) {
            unset(self::$states[$root]);

            return [];
        }
        for ($attempt = 0; $attempt < 3; $attempt++) {
            if (! isset(self::$states[$root]) || microtime(true) - self::$states[$root]['built_at'] >= 60) {
                $this->rebuild($root);
            }
            $state = &self::$states[$root];
            [$generation, $offset, $lines] = $this->readJournal($root, $state['offset']);
            if ($generation !== $state['generation'] || $offset < $state['offset']) {
                unset(self::$states[$root]);

                continue;
            }
            foreach ($lines as $line) {
                $name = substr($line, 1);
                if (! preg_match('/^[0-9]{20}-[a-f0-9]{64}$/D', $name)) {
                    continue;
                }
                $event = substr($name, 21);
                if ($line[0] === '+') {
                    unset($state['removed'][$name]);
                    $state['queues'][$event] ??= new SplMinHeap;
                    $state['queues'][$event]->insert($name);
                } elseif ($line[0] === '-') {
                    $state['removed'][$name] = true;
                }
                $state['dirty'][$event] = true;
            }
            $state['offset'] = $offset;
            foreach (array_keys($state['dirty']) as $event) {
                unset($state['heads'][$event]);
                $queue = $state['queues'][$event] ?? null;
                while ($queue !== null && ! $queue->isEmpty()) {
                    $name = $queue->top();
                    $path = $root.'/'.$name;
                    if (isset($state['removed'][$name]) || ! is_file($path.'/meta.json')) {
                        $queue->extract();

                        continue;
                    }
                    $meta = json_decode(file_get_contents($path.'/meta.json'), true, flags: JSON_THROW_ON_ERROR);
                    $state['heads'][$event] = ['path' => $path, 'feed' => $meta['feed'] ?? null, 'ready_at' => (float) ($meta['ready_at'] ?? $meta['received_at'])];
                    break;
                }
                if ($queue?->isEmpty()) {
                    unset($state['queues'][$event]);
                }
            }
            $state['dirty'] = [];
            $heads = $state['heads'];
            uasort($heads, static fn (array $a, array $b): int => ($a['ready_at'] <=> $b['ready_at']) ?: strcmp($a['path'], $b['path']));

            return array_values(array_column($heads, 'path'));
        }
        throw new RuntimeException('Betfair inbox index changed repeatedly; deliveries retained for retry.');
    }

    private function rebuild(string $root): void
    {
        [$generation, $offset] = $this->readJournal($root);
        $state = ['generation' => $generation, 'offset' => $offset, 'built_at' => microtime(true),
            'queues' => [], 'heads' => [], 'dirty' => [], 'removed' => []];
        $directory = opendir($root);
        if ($directory === false) {
            throw new RuntimeException('Cannot index Betfair inbox directory.');
        }
        try {
            while (($name = readdir($directory)) !== false) {
                if (! preg_match('/^[0-9]{20}-[a-f0-9]{64}$/D', $name)) {
                    continue;
                }
                $event = substr($name, 21);
                $state['queues'][$event] ??= new SplMinHeap;
                $state['queues'][$event]->insert($name);
                $state['dirty'][$event] = true;
            }
        } finally {
            closedir($directory);
        }
        $state['built_at'] = microtime(true);
        self::$states[$root] = $state;
    }

    /** @return array{?string, int, list<string>} */
    private function readJournal(string $root, ?int $from = null): array
    {
        $path = $root.'/.ready-journal';
        if (! is_file($path)) {
            return [null, 0, []];
        }
        $file = fopen($path, 'rb');
        if ($file === false) {
            throw new RuntimeException('Cannot read Betfair inbox journal.');
        }
        try {
            if (! flock($file, LOCK_SH)) {
                throw new RuntimeException('Cannot lock Betfair inbox journal.');
            }
            $generation = trim((string) fgets($file));
            $header = ftell($file);
            $size = fstat($file)['size'];
            if ($from === null) {
                return [$generation, $size, []];
            }
            fseek($file, max($header, min($from, $size)));
            $lines = [];
            while (($line = fgets($file)) !== false) {
                $lines[] = rtrim($line, "\r\n");
            }

            return [$generation, ftell($file), $lines];
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    private function journal(string $root, string $line): void
    {
        $file = fopen($root.'/.ready-journal', 'c+b');
        if ($file === false) {
            throw new RuntimeException('Cannot open Betfair inbox journal; delivery retained.');
        }
        try {
            if (! flock($file, LOCK_EX)) {
                throw new RuntimeException('Cannot lock Betfair inbox journal.');
            }
            $size = fstat($file)['size'];
            if ($size === 0 || $size >= self::JOURNAL_LIMIT) {
                if (! ftruncate($file, 0) || ! rewind($file)) {
                    throw new RuntimeException('Cannot rotate Betfair inbox journal.');
                }
                $this->write($file, bin2hex(random_bytes(16))."\n");
            }
            fseek($file, 0, SEEK_END);
            $this->write($file, $line."\n");
            if (! fflush($file)) {
                throw new RuntimeException('Cannot flush Betfair inbox journal.');
            }
        } finally {
            flock($file, LOCK_UN);
            fclose($file);
        }
    }

    /** @param resource $file */
    private function write(mixed $file, string $text): void
    {
        if (fwrite($file, $text) !== strlen($text)) {
            throw new RuntimeException('Cannot append Betfair inbox journal; delivery retained.');
        }
    }
}
