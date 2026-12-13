<?php

namespace App\Console\Commands;

use App\Models\MatchScenario;
use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioData;
use App\Services\MatchScenarioRules;
use App\Services\MatchScenarioWriter;
use App\Services\OddsMonitorMarkets;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Throwable;

class DiagnoseMatchScenarios extends Command
{
    protected $signature = 'scenarios:diagnose {--match= : Optional team fragment; no keys or credentials} {--due : Include imminent fixtures, prioritizing current analysis windows}';

    protected $description = 'Trace scenario filters, timing, queue and publication without making model calls or changing data';

    private function bookSummary(string $sport, object $fixture): array
    {
        [$prefix, $table] = OddsMonitorMarkets::SPORTS[$sport];
        $record = json_decode($fixture->payload ?? '{}', true) ?? [];
        $cache = sportsMatchRecordCache($prefix.':matches');
        $cached = $cache?->read(matchKeys: [$fixture->unique_key])[$fixture->unique_key] ?? null;
        if (is_array($cached)) {
            $record = array_replace($record, $cached);
        }
        $runners = [];
        $source = is_array($cached) ? 'individual_cache' : 'fixture_payload';
        if (empty($record['markets'])) {
            $source = 'database';
            foreach (DB::table($table.'_markets')->where($table.'_match_unique_key', $fixture->unique_key)->pluck('payload') as $payload) {
                $row = json_decode($payload, true);
                if (is_array($row)) {
                    $runners[] = $row;
                }
            }
        } else {
            $runners = array_merge([], ...array_values($record['markets']));
        }
        $groups = [];
        foreach ($runners as $runner) {
            if (! OddsMonitorMarkets::matches($runner, 'match', $sport)) {
                continue;
            }
            $key = (string) ($runner['marketId'] ?? 'missing');
            $groups[$key][] = ['runner' => $runner['runner'] ?? null, 'matched' => $runner['matched'] ?? null,
                'status' => $runner['market_status'] ?? 'OPEN', 'type' => $runner['marketType'] ?? null];
        }
        $cache?->releaseReadSnapshot();

        return ['source' => $source, 'total_runner_count' => count($runners), 'match_books' => array_slice($groups, 0, 3, true)];
    }

    public function handle(MatchScenarioData $data, MatchScenarioRules $engine, MatchScenarioWriter $writer): int
    {
        $needle = trim((string) $this->option('match'));
        if (mb_strlen($needle) > 80) {
            $this->error('Match filter is too long.');

            return self::FAILURE;
        }
        $status = ['utc' => now()->toIso8601String(), 'enabled' => (bool) config('match_scenarios.enabled'),
            'model' => config('match_scenarios.anthropic_model'), 'provider_configured' => $writer->ready(),
            'queue_connection' => config('queue.default'), 'queue' => config('match_scenarios.queue'),
            'key_org' => 'Model authentication alone does not identify the Console organization; verify the key workspace in Console.',
            'windows_minutes' => ['preliminary' => [58, 62], 'final_generation' => [12, 15], 'final_publish' => 5]];
        try {
            $status['dispatch_heartbeat'] = Cache::get('MatchScenarios:dispatch');
        } catch (Throwable) {
            $status['dispatch_heartbeat'] = 'cache_unavailable';
        }
        try {
            $status['queue_size'] = Queue::connection()->size(config('match_scenarios.queue'));
        } catch (Throwable) {
            $status['queue_size'] = 'unavailable';
        }
        if (! Schema::hasTable('match_scenarios') || ! Schema::hasTable('match_scenario_settings')) {
            $status['storage'] = 'missing_scenario_tables';
            $this->line(json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::FAILURE;
        }
        $settings = MatchScenarioSetting::query()->where('name', 'default')->first();
        $rules = MatchScenarioRules::upgradeLegacyRules($settings?->rules ?? config('match_scenarios.rules'));
        $status['rule_priority'] = $rules['priority'] ?? [];
        $status['analyses_by_status'] = MatchScenario::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all();
        $status['recent_analyses'] = MatchScenario::query()->orderByDesc('updated_at')->limit(10)
            ->get(['id', 'sport', 'event_id', 'stage', 'status', 'home', 'away', 'kickoff_at', 'publish_at', 'completed_at', 'attempts', 'failure_code'])->toArray();
        $counts = [];
        $samples = [];
        foreach (OddsMonitorMarkets::SPORTS as $sport => [$prefix, $table]) {
            $base = DB::table($table.'_matches')->whereBetween('start_timestamp', [now()->subHours(6)->timestamp, now()->addHours(48)->timestamp]);
            $counts[$sport] = ['upcoming_linked_prematch' => (clone $base)->where('result_status', 'Prematch')->whereNotNull('betfair_match_id')
                ->where('start_timestamp', '>', now()->timestamp)->count()];
            foreach (['preliminary' => [58, 62], 'final' => [12, 15]] as $stage => [$minimum, $maximum]) {
                $counts[$sport][$stage.'_window'] = (clone $base)->where('result_status', 'Prematch')->whereNotNull('betfair_match_id')
                    ->whereBetween('start_timestamp', [now()->addMinutes($minimum)->timestamp, now()->addMinutes($maximum)->timestamp])->count();
            }
            $query = clone $base;
            if ($needle !== '') {
                $query->where(fn ($query) => $query->where('team1', 'like', '%'.$needle.'%')->orWhere('team2', 'like', '%'.$needle.'%'));
            } else {
                $query->where('start_timestamp', '>', now()->timestamp)->where('result_status', 'Prematch')->whereNotNull('betfair_match_id');
                if ($this->option('due')) {
                    $query->where('start_timestamp', '<=', now()->addMinutes(75)->timestamp)
                        ->orderByRaw('CASE WHEN start_timestamp BETWEEN ? AND ? OR start_timestamp BETWEEN ? AND ? THEN 0 ELSE 1 END',
                            [now()->addMinutes(12)->timestamp, now()->addMinutes(15)->timestamp, now()->addMinutes(58)->timestamp, now()->addMinutes(62)->timestamp]);
                }
            }
            foreach ($query->orderBy('start_timestamp')->limit($needle !== '' ? 8 : ($this->option('due') ? 12 : 1))->get() as $fixture) {
                $minutes = ($fixture->start_timestamp - now()->timestamp) / 60;
                $sample = ['sport' => $sport, 'match' => $fixture->team1.' — '.$fixture->team2, 'betfair_match_id' => $fixture->betfair_match_id,
                    'minutes_to_kickoff' => round($minutes, 2), 'status' => $fixture->result_status,
                    'stage_due' => $minutes >= 58 && $minutes <= 62 ? 'preliminary' : ($minutes >= 12 && $minutes <= 15 ? 'final' : 'outside_generation_windows')];
                if ($fixture->betfair_match_id !== null) {
                    try {
                        $evidence = $data->build($sport, $fixture);
                        $threshold = $engine->minimumVolume((string) $evidence['league'], (string) $evidence['country'], $rules);
                        $sample['matched_total'] = $evidence['matched_total'];
                        $sample['minimum_volume'] = $threshold;
                        $sample['volume_passes'] = is_numeric($evidence['matched_total']) && $evidence['matched_total'] >= $threshold;
                        $sample['volume_filter'] = ! is_numeric($evidence['matched_total']) ? 'missing_or_incomplete_market' : ($sample['volume_passes'] ? 'passed' : 'below_minimum');
                        $sample['market_book_summary'] = $this->bookSummary($sport, $fixture);
                        $sample['data_gaps'] = array_slice($evidence['data_gaps'], 0, 4);
                        $sample['saved_stages'] = MatchScenario::query()->where('sport', $sport)->where('event_id', (string) $fixture->betfair_match_id)
                            ->get(['stage', 'status', 'attempts', 'failure_code', 'publish_at', 'completed_at'])->toArray();
                    } catch (Throwable $error) {
                        $sample['data_build'] = 'failed';
                        $sample['data_build_error'] = $error::class;
                        $sample['data_build_location'] = basename($error->getFile()).':'.$error->getLine();
                    }
                }
                $samples[] = $sample;
            }
        }
        $status['fixture_counts'] = $counts;
        $status['sample_matches'] = $samples;
        $this->line(json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return self::SUCCESS;
    }
}
