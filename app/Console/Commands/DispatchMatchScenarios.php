<?php

namespace App\Console\Commands;

use App\Jobs\GenerateMatchScenario;
use App\Models\MatchScenario;
use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioData;
use App\Services\MatchScenarioRules;
use App\Services\MatchScenarioTiming;
use App\Services\MatchScenarioWriter;
use App\Services\OddsMonitorMarkets;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

class DispatchMatchScenarios extends Command
{
    protected $signature = 'scenarios:dispatch';

    protected $description = 'Prepare one final market view five minutes before kickoff and expire five-day archives';

    private array $counts = [];

    public function handle(MatchScenarioData $data, MatchScenarioRules $engine, MatchScenarioWriter $writer): int
    {
        $lock = Cache::lock('MatchScenarios:dispatch:working', 300);
        if (! $lock->get()) {
            $this->info('A scenario dispatch is already running.');

            return self::SUCCESS;
        }
        $this->counts = ['candidates' => 0, 'existing' => 0, 'volume_rejected' => 0, 'created' => 0, 'queued' => 0];
        $heartbeat = ['at' => now()->timestamp, 'state' => 'running', 'enabled' => (bool) config('match_scenarios.enabled'), 'provider_configured' => $writer->ready()];
        try {
            Cache::put('MatchScenarios:dispatch', $heartbeat, 86400);
            $exit = $this->dispatchDue($data, $engine, $writer);
            $heartbeat['state'] = ! config('match_scenarios.enabled') || ! $writer->ready() ? 'disabled' : 'completed';
            $heartbeat['at'] = now()->timestamp;
            Cache::put('MatchScenarios:dispatch', $heartbeat + ['counts' => $this->counts], 86400);

            $this->info('Scenario dispatch '.$heartbeat['state'].': '.json_encode($this->counts, JSON_THROW_ON_ERROR));

            return $exit;
        } catch (Throwable $error) {
            $heartbeat['state'] = 'failed';
            Cache::put('MatchScenarios:dispatch', $heartbeat + ['counts' => $this->counts], 86400);
            throw $error;
        } finally {
            $lock->release();
        }
    }

    private function dispatchDue(MatchScenarioData $data, MatchScenarioRules $engine, MatchScenarioWriter $writer): int
    {
        if (MatchScenario::query()->where('expires_at', '<=', now())->where('status', 'ready')->exists()) {
            $this->callSilent('scenarios:review-results');
        }
        MatchScenario::query()->where('expires_at', '<=', now())->delete();
        if (! config('match_scenarios.enabled') || ! $writer->ready()) {
            $this->info('Match scenarios are disabled or provider configuration is missing. Expired archives removed.');

            return self::SUCCESS;
        }
        $settings = MatchScenarioSetting::current();
        MatchScenarioRules::validateRules($settings->rules);
        $now = now()->timestamp;
        foreach (OddsMonitorMarkets::SPORTS as $sport => [$prefix, $table]) {
            foreach (['final' => [MatchScenarioTiming::FINAL_MINIMUM_SECONDS, MatchScenarioTiming::FINAL_MAXIMUM_SECONDS]] as $stage => [$minimum, $maximum]) {
                DB::table($table.'_matches')->where('result_status', 'Prematch')->whereNotNull('betfair_match_id')
                    ->whereBetween('start_timestamp', [$now + $minimum, $now + $maximum])->lazyById(10)->each(function (object $fixture) use ($sport, $stage, $data, $engine, $settings): void {
                        $this->counts['candidates']++;
                        $existing = MatchScenario::query()->where('sport', $sport)->where('event_id', (string) $fixture->betfair_match_id)->where('stage', $stage)->first();
                        if ($existing !== null) {
                            $this->counts['existing']++;
                            if ($existing->status === 'pending') {
                                GenerateMatchScenario::dispatch($existing->id);
                                $this->counts['queued']++;
                            }

                            return;
                        }
                        $evidence = $data->build($sport, $fixture);
                        if (! is_numeric($evidence['matched_total']) || $evidence['matched_total'] < $engine->minimumVolume((string) $evidence['league'], (string) $evidence['country'], $settings->rules)) {
                            $this->counts['volume_rejected']++;

                            return;
                        }
                        $decision = $engine->evaluate($evidence, $settings->rules);
                        $kickoff = CarbonImmutable::createFromTimestamp((int) $fixture->start_timestamp, 'UTC');
                        $scenario = MatchScenario::query()->firstOrCreate(['sport' => $sport, 'event_id' => (string) $fixture->betfair_match_id, 'stage' => $stage],
                            ['home' => $fixture->team1, 'away' => $fixture->team2, 'league' => $fixture->tournament, 'kickoff_at' => $kickoff,
                                'publish_at' => $stage === 'final' ? $kickoff->subMinutes(5) : now(), 'expires_at' => $kickoff->addDays(5),
                                'level' => $decision['level'], 'decision' => $decision, 'evidence' => $evidence,
                                'settings_snapshot' => ['system_prompt' => $settings->system_prompt, 'rules' => $settings->rules, 'version' => $settings->updated_at?->toIso8601String()]]);
                        $this->counts['created']++;
                        GenerateMatchScenario::dispatch($scenario->id);
                        $this->counts['queued']++;
                    });
            }
        }

        return self::SUCCESS;
    }
}
