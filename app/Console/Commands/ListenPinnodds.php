<?php

namespace App\Console\Commands;

use Amp\Http\Client\HttpClientBuilder;
use Amp\Http\Client\Request;
use App\Http\Controllers\Users\Football\FootballSyncController;
use App\Jobs\ProcessAlert;
use App\Services\AlertService;
use App\Services\OddsMonitorDrops;
use Illuminate\Console\Command;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Broadcast;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Revolt\EventLoop;
use Throwable;

use function Amp\async;
use function Amp\delay;
use function Amp\Future\await;

class ListenPinnodds extends Command
{
    protected $signature = 'pinnodds:listen {--check : Inspect cached sports and listener version without opening a feed connection}';

    protected $description = 'Listen to supported Pinnodds prematch drops and share them through Redis';

    /** @var array<string, array<string, array{string, string}>> */
    private array $leagueMappings = [];

    /** @var array<string, array{competition: array{string, string}, expires: int}> */
    private array $eligibleParents = [];

    private int $lastParentCleanup = 0;

    /** @var array<string, mixed> */
    private array $runtime = [];

    public function handle(): int
    {
        if ($this->option('check')) {
            $cached = getInRedis('Pinnacle:drops', readOnly: true) ?? [];
            $counts = [];
            foreach (['alerts', 'signals'] as $group) {
                $counts[$group] = array_count_values(array_map(static fn (array $drop): string => (string) ($drop['sport'] ?? 'unknown'), $cached[$group] ?? []));
            }
            $runningHash = $cached['listener']['code_sha256'] ?? null;
            $this->line(json_encode([
                'sports' => $counts, 'feeds' => $cached['feeds'] ?? [], 'updated_at' => $cached['updated_at'] ?? null,
                'listener' => $cached['listener'] ?? null,
                'code_matches_disk' => $runningHash === null ? null : hash_equals(hash_file('sha256', __FILE__), $runningHash),
            ], JSON_THROW_ON_ERROR));

            return self::SUCCESS;
        }
        $key = (string) config('services.pinnodds.key');
        if ($key === '') {
            $this->error('PINACLE_ODDS_KEY is missing.');

            return self::FAILURE;
        }

        $this->runtime = ['started_at' => time(), 'pid' => getmypid(), 'code_sha256' => hash_file('sha256', __FILE__), 'received_by_sport' => []];
        $this->loadLeagueMappings();

        $lockSeconds = 120;
        $listenerLock = Cache::store('redis')->lock('Pinnacle:listener', $lockSeconds);
        if (! $listenerLock->get()) {
            $this->warn('Waiting for the previous Pinnodds listener lock.');

            try {
                $listenerLock->betweenBlockedAttemptsSleepFor(2000)->block($lockSeconds + 5);
            } catch (LockTimeoutException) {
                $this->warn('Pinnodds listener is already running.');

                return self::SUCCESS;
            }
        }

        $pending = [];
        $monitorPending = [];
        $feeds = array_fill_keys(['prematch'], ['status' => 'connecting', 'last_frame_at' => 0]);
        $bodies = [];
        $dirty = true;
        $lastFlushAt = 0;
        $client = (new HttpClientBuilder)->retry(0)->build();
        $flush = function () use (&$pending, &$monitorPending, &$feeds, &$dirty, &$lastFlushAt): void {
            if (! $dirty && time() - $lastFlushAt < 30) {
                return;
            }
            if ($monitorPending !== []) {
                $monitorPending = array_filter($monitorPending, static fn (array $drop): bool => $drop['monitor_received_at'] > microtime(true) - 300);
                try {
                    app(OddsMonitorDrops::class)->capture(array_values($monitorPending));
                    $monitorPending = [];
                } catch (Throwable $error) {
                    Log::warning('Odds monitor drop capture deferred', ['exception' => $error::class]);
                }
            }
            try {
                $this->storeDrops($pending, $feeds);
            } catch (Throwable $e) {
                Log::warning('Pinnodds cache update or alert dispatch failed', [
                    'exception' => $e::class, 'code' => $e->getCode(), 'pending_alerts' => count($pending),
                ]);

                return;
            }
            try {
                if (app(FootballSyncController::class)->mergePinnacleDrops(array_values(array_filter($pending, static fn (array $drop): bool => isset($drop['pinnacle_competition']) && $drop['drop_pct'] >= 1)), deferIfBusy: true)) {
                    $pending = [];
                }
            } catch (Throwable $e) {
                Log::warning('Pinnacle Football filter update deferred; pending signals retained', ['exception' => $e::class]);
            }
            $dirty = false;
            $lastFlushAt = time();
            try {
                Broadcast::on('sports.pinnacle.drops')->as('drops.updated')->with(['refresh' => true])->sendNow();
            } catch (Throwable $e) {
                Log::warning('Pinnodds refresh broadcast failed; feed remains connected', ['exception' => $e::class]);
            }
        };
        $cleanup = function () use ($listenerLock, &$bodies, &$feeds, &$dirty, $flush): void {
            try {
                foreach ($bodies as $body) {
                    $body->close();
                }
                foreach ($feeds as &$feed) {
                    $feed['status'] = 'disconnected';
                }
                unset($feed);
                $dirty = true;
                $flush();
            } finally {
                $listenerLock->release();
            }
        };
        register_shutdown_function($cleanup);
        $stop = static function (): void {
            exit(self::SUCCESS);
        };
        EventLoop::onSignal(SIGINT, $stop);
        EventLoop::onSignal(SIGTERM, $stop);
        EventLoop::repeat(30, function () use ($listenerLock, $lockSeconds): void {
            try {
                if ($listenerLock->refresh($lockSeconds)) {
                    return;
                }
            } catch (Throwable $e) {
                Log::error('Pinnodds listener lock refresh failed', ['exception' => $e::class]);
            }
            $this->error('Pinnodds listener lost its lock.');
            exit(self::FAILURE);
        });
        EventLoop::repeat(2, $flush);
        $flush();

        $listeners = [];
        foreach (['prematch' => '/odds-drop-prematch'] as $mode => $path) {
            $listeners[] = async(function () use ($client, $key, $mode, $path, &$pending, &$monitorPending, &$feeds, &$bodies, &$dirty): void {
                $backoff = 1;
                while (true) {
                    $retryAfter = 0;
                    $feeds[$mode]['status'] = 'connecting';
                    $dirty = true;
                    try {
                        $request = new Request(rtrim((string) config('services.pinnodds.url'), '/').$path.'?min_drop=1');
                        $request->setHeader('x-api-key', $key);
                        $request->setHeader('Accept', 'text/event-stream');
                        $request->setTcpConnectTimeout(5);
                        $request->setTransferTimeout(0);
                        $request->setInactivityTimeout(90);
                        $request->setBodySizeLimit(0);
                        $response = $client->request($request);
                        $bodies[$mode] = $response->getBody();
                        if ($response->getStatus() !== 200) {
                            $retryAfter = in_array($response->getStatus(), [401, 403], true) ? 300 : max(0, (int) $response->getHeader('Retry-After'));
                            throw new \RuntimeException('Pinnodds SSE returned HTTP '.$response->getStatus());
                        }
                        if (! str_starts_with(strtolower((string) $response->getHeader('Content-Type')), 'text/event-stream')) {
                            throw new \RuntimeException('Pinnodds response is not an SSE stream.');
                        }
                        $feeds[$mode] = ['status' => 'connected', 'last_frame_at' => time()];
                        $dirty = true;
                        $this->info('Connected to Pinnodds '.$mode.' drops.');
                        $buffer = '';
                        $dataLines = [];
                        $dataSize = 0;
                        while (($chunk = $bodies[$mode]->read()) !== null) {
                            $feeds[$mode]['last_frame_at'] = time();
                            $buffer .= $chunk;
                            if (strlen($buffer) > 8_000_000) {
                                throw new \RuntimeException('Pinnodds SSE frame exceeds the size limit.');
                            }
                            while (($lineEnd = strpos($buffer, "\n")) !== false) {
                                $line = rtrim(substr($buffer, 0, $lineEnd), "\r");
                                $buffer = substr($buffer, $lineEnd + 1);
                                if (str_starts_with($line, 'data:')) {
                                    $dataSize += strlen($line);
                                    if ($dataSize > 8_000_000) {
                                        throw new \RuntimeException('Pinnodds SSE event exceeds the size limit.');
                                    }
                                    $dataLines[] = ltrim(substr($line, 5), ' ');
                                } elseif ($line === '' && $dataLines !== []) {
                                    $frame = json_decode(implode("\n", $dataLines), true);
                                    $dataLines = [];
                                    $dataSize = 0;
                                    if (! is_array($frame)) {
                                        continue;
                                    }
                                    if (($frame['type'] ?? null) === 'error') {
                                        $errorCode = (string) ($frame['error'] ?? 'unknown');
                                        $retryAfter = in_array($errorCode, ['plan_lacks_sse', 'invalid_key', 'unauthorized', 'key_expired'], true) ? 300 : 60;
                                        throw new \RuntimeException('Pinnodds SSE error: '.$errorCode);
                                    }
                                    $backoff = 1;
                                    if (isset($frame['type'])) {
                                        continue;
                                    }
                                    foreach ($this->normalizeDrops($frame, $mode, monitorOnly: true) as $alertKey => $drop) {
                                        $monitorPending[$drop['sport'].'|'.$alertKey] ??= $drop + ['monitor_received_at' => microtime(true)];
                                    }
                                    $monitorPending = array_slice($monitorPending, -5000, null, true);
                                    $drops = $this->normalizeDrops($frame, $mode);
                                    foreach ($drops as $drop) {
                                        $sport = $drop['sport'];
                                        $this->runtime['received_by_sport'][$sport] = ($this->runtime['received_by_sport'][$sport] ?? 0) + 1;
                                    }
                                    $drops = array_replace($drops, $this->filterCompetitions($drops));
                                    if ($drops !== []) {
                                        $pending = array_replace($pending, $drops);
                                        $dirty = true;
                                    }
                                }
                            }
                        }
                        throw new \RuntimeException('Pinnodds SSE stream closed.');
                    } catch (Throwable $e) {
                        $feeds[$mode]['status'] = 'disconnected';
                        $dirty = true;
                        $this->warn('Pinnodds '.$mode.' disconnected; retrying in '.max($backoff, $retryAfter).' seconds.');
                        Log::warning('Pinnodds SSE disconnected', [
                            'mode' => $mode,
                            'exception' => $e::class,
                            'reason' => $e instanceof \RuntimeException ? str_replace($key, '[redacted]', $e->getMessage()) : 'Transport failure',
                            'retry_in_seconds' => max($backoff, $retryAfter),
                        ]);
                    } finally {
                        if (isset($bodies[$mode])) {
                            $bodies[$mode]->close();
                            unset($bodies[$mode]);
                        }
                    }
                    delay(max($backoff, $retryAfter));
                    $backoff = min($backoff * 2, 60);
                }
            });
        }
        await($listeners);

        return self::SUCCESS;
    }

    /** @return array<string, array<string, mixed>> */
    private function normalizeDrops(array $frame, string $mode, bool $monitorOnly = false): array
    {
        $alerts = [];
        if ($mode !== 'prematch') {
            return [];
        }
        foreach (array_is_list($frame) ? $frame : [$frame] as $drop) {
            if (! is_array($drop) || empty($drop['home']) || empty($drop['away']) || ! isset($drop['id'])) {
                continue;
            }
            $sport = AlertService::pinnacleSport($drop);
            if ($monitorOnly && $sport === '') {
                $sport = str_replace(['_', ' '], '-', strtolower((string) ($drop['sport'] ?? '')));
            }
            $monitorDrop = array_replace($drop, ['sport' => $sport, 'feed' => $mode]);
            if ($monitorOnly ? (OddsMonitorDrops::identity($monitorDrop) === null || (AlertService::pinnacleStartsAt($drop) > 0 && AlertService::pinnacleStartsAt($drop) <= time())) : ! AlertService::allowsPinnacleMarket($drop)) {
                continue;
            }
            $from = (float) ($drop['from_price'] ?? 0);
            $to = (float) ($drop['to_price'] ?? 0);
            if (! is_finite($from) || ! is_finite($to) || $from <= 1 || $to <= 1 || $to >= $from) {
                continue;
            }
            $alerted = is_numeric($drop['alerted'] ?? null) ? (int) $drop['alerted'] : time();
            if ($alerted > 100_000_000_000) {
                $alerted = (int) floor($alerted / 1000);
            }
            $alertKey = hash('sha256', implode('|', [$mode, $drop['id'], $drop['period'] ?? 0, $drop['sect'] ?? '', $drop['outcome'] ?? '', $drop['point'] ?? $drop['points'] ?? $drop['hdp'] ?? '', $alerted, $from, $to]));
            $alerts[$alertKey] = array_replace($drop, [
                'alert_key' => $alertKey,
                'feed' => $mode,
                'sport' => $sport,
                'is_live' => filter_var($drop['is_live'] ?? ($mode === 'live'), FILTER_VALIDATE_BOOLEAN),
                'from_price' => $from,
                'to_price' => $to,
                'alerted' => $alerted,
                'drop_pct' => (($from - $to) / $from) * 100,
            ]);
        }

        return $alerts;
    }

    private function loadLeagueMappings(): void
    {
        $this->leagueMappings = [];
        $mappings = DB::table('pinnacle_league_mappings')->whereNotNull('provider_league_id')->get();
        foreach ($mappings as $mapping) {
            $competition = [$mapping->country, $mapping->league];
            if ($mapping->sport === 'soccer' && ! FootballSyncController::allowsFootballCompetition([
                'tournament_country' => $mapping->country, 'tournament' => $mapping->league,
            ])) {
                continue;
            }
            $this->leagueMappings[$mapping->sport]['id:'.$mapping->provider_league_id] = $competition;
            if ($mapping->provider_league_name !== null) {
                $this->leagueMappings[$mapping->sport]['name:'.mb_strtolower($mapping->provider_league_name)] = $competition;
            }
        }
    }

    /** @param array<string, array<string, mixed>> $drops
     * @return array<string, array<string, mixed>>
     */
    private function filterCompetitions(array $drops): array
    {
        $accepted = [];
        $children = [];
        $now = time();
        if ($now - $this->lastParentCleanup >= 60) {
            $this->eligibleParents = array_filter($this->eligibleParents, static fn (array $parent): bool => $parent['expires'] > $now);
            $this->lastParentCleanup = $now;
        }
        foreach ($drops as $key => $drop) {
            $sport = $drop['sport'] === 'football' ? 'soccer' : $drop['sport'];
            $mappings = $this->leagueMappings[$sport] ?? [];
            $name = trim((string) ($drop['league_name'] ?? $drop['league'] ?? ''));
            $competition = AlertService::pinnacleCompetition($drop);
            $mappedByName = $mappings['name:'.mb_strtolower($name)] ?? null;
            $mappedById = $mappings['id:'.($drop['league_id'] ?? '')] ?? null;
            $country = $drop['country'] ?? '';
            $country = trim((string) (is_array($country) ? ($country['name'] ?? '') : $country));
            if ($country !== '' && $sport === 'soccer' && $mappedByName !== null
                && strcasecmp($country, explode(' - ', $name, 2)[0]) !== 0
                && ! in_array(strtolower(trim(explode(' - ', $name, 2)[0])), ['uefa', 'europe', 'fifa', 'world', 'international'], true)) {
                continue;
            }

            $competition ??= $mappedByName;
            if ($mappedById !== null && $name !== '' && $competition !== $mappedById) {
                continue;
            }
            if ($mappedById !== null && $name === '' && $sport === 'soccer' && $country !== ''
                && strcasecmp($country, $mappedById[0]) !== 0) {
                continue;
            }
            $competition ??= $mappedById;

            if ($competition === null) {
                if ($name === '' && ! empty($drop['parent_id']) && empty($drop['league_id'])) {
                    $children[$key] = $drop;
                }

                continue;
            }
            $drop['pinnacle_competition'] = $competition;
            $accepted[$key] = $drop;
            if (empty($drop['parent_id'])) {
                $this->eligibleParents[$drop['sport'].'|'.$drop['id']] = [
                    'competition' => $competition, 'expires' => $now + 10800,
                ];
            }
        }

        foreach ($children as $key => $drop) {
            $parent = $this->eligibleParents[$drop['sport'].'|'.$drop['parent_id']] ?? null;
            if ($parent !== null && $parent['expires'] > $now) {
                $drop['pinnacle_competition'] = $parent['competition'];
                $accepted[$key] = $drop;
            }
        }

        return array_replace(array_intersect_key($drops, $accepted), $accepted);
    }

    /** @param array<string, array<string, mixed>> $pending */
    private function storeDrops(array $pending, array $feeds): void
    {
        $pending = array_filter($pending, [AlertService::class, 'allowsPinnacleMarket']);
        $parents = [];
        $monitorDrops = [];
        withRedisLock('Pinnacle:drops', function () use ($pending, $feeds, &$parents, &$monitorDrops): void {
            $cached = getInRedis('Pinnacle:drops') ?? [];
            $alerts = [];
            foreach ([...($cached['signals'] ?? []), ...($cached['alerts'] ?? [])] as $alert) {
                $mode = $alert['feed'] ?? (($alert['is_live'] ?? false) ? 'live' : 'prematch');
                $alerts = array_replace($alerts, $this->normalizeDrops([$alert], $mode));
            }
            $receivedAt = microtime(true);
            $monitorDrops = $pending;
            foreach ($monitorDrops as $key => &$drop) {
                $drop['monitor_received_at'] = $alerts[$key]['monitor_received_at'] ?? $receivedAt;
            }
            unset($drop);
            $alerts = array_replace($alerts, $monitorDrops);
            $signals = array_filter($alerts, static fn (array $alert): bool => (float) ($alert['monitor_received_at'] ?? $alert['alerted'] ?? 0) >= $receivedAt - 1800);
            uasort($signals, static fn (array $left, array $right): int => (int) $right['alerted'] <=> (int) $left['alerted']);
            $signals = array_values(array_slice($signals, 0, 5000, true));
            $dashboardCutoff = $receivedAt - 420;
            $dashboardAlerts = array_values(array_filter($alerts, static fn (array $alert): bool => ($alert['monitor_received_at'] ?? $alert['alerted']) > $dashboardCutoff));
            usort($dashboardAlerts, static fn (array $left, array $right): int => ($right['monitor_received_at'] ?? $right['alerted']) <=> ($left['monitor_received_at'] ?? $left['alerted']));
            Redis::set('Pinnacle:drops', json_encode(['alerts' => $dashboardAlerts, 'signals' => $signals, 'feeds' => $feeds, 'updated_at' => time(), 'listener' => $this->runtime ?: null], JSON_THROW_ON_ERROR));
            Redis::expire('Pinnacle:drops', 1800);
            $parentIds = [];
            foreach ($pending as $drop) {
                if (! empty($drop['parent_id'])) {
                    $parentIds[$drop['sport']][$drop['parent_id']] = true;
                }
            }
            if ($parentIds !== []) {
                foreach ($signals as $event) {
                    if (isset($parentIds[$event['sport']][$event['id']]) && ! isset($parents[$event['sport']][$event['id']])
                        && ! (in_array(strtolower(trim($event['home'])), ['yes', 'no'], true) && in_array(strtolower(trim($event['away'])), ['yes', 'no'], true))) {
                        $parents[$event['sport']][$event['id']] = array_intersect_key($event, array_flip(['id', 'sport', 'home', 'away', 'country', 'league', 'starts', 'start', 'alerted']));
                    }
                }
            }
        });
        try {
            app(OddsMonitorDrops::class)->capture(array_values($monitorDrops));
        } catch (Throwable $error) {
            Log::warning('Odds monitor drop history persistence deferred', ['exception' => $error::class]);
        }

        foreach (array_chunk($monitorDrops, 100) as $batch) {
            $batchParents = [];
            foreach ($batch as $drop) {
                $sport = $drop['sport'];
                $parentId = $drop['parent_id'] ?? null;
                if (isset($parents[$sport][$parentId])) {
                    $batchParents[$sport][$parentId] = $parents[$sport][$parentId];
                }
            }
            ProcessAlert::dispatch('pinnacle', ['alerts' => $batch, 'parents' => $batchParents, 'mapped_notifications_only' => true]);
        }
    }
}
