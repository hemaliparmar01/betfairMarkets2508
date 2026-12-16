<?php

namespace App\Console\Commands;

use App\Models\MatchScenario;
use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioWriter;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;
use Throwable;

class CheckMatchScenarios extends Command
{
    protected $signature = 'scenarios:check {--api-test : Make one non-publishing bilingual provider self-test}';

    protected $description = 'Report safe Match Scenarios configuration and optional provider connectivity without displaying credentials';

    public function handle(MatchScenarioWriter $writer): int
    {
        $status = ['enabled' => (bool) config('match_scenarios.enabled'), 'provider' => $writer->provider(), 'model' => $writer->model(),
            'provider_configured' => $writer->ready(), 'languages' => ['ka', 'en'], 'queue' => config('match_scenarios.queue')];
        $success = true;
        try {
            $status['storage_ready'] = Schema::hasTable('match_scenarios') && Schema::hasTable('match_scenario_settings');
            $success = $status['storage_ready'];
            $status['analyses'] = $status['storage_ready'] ? MatchScenario::query()->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all() : [];
        } catch (Throwable) {
            $status['storage_ready'] = false;
            $status['database_check'] = 'unavailable';
            $success = false;
        }
        if ($this->option('api-test')) {
            $status['api_test'] = 'not_configured';
            $success = false;
            if ($writer->ready()) {
                try {
                    $settings = MatchScenarioSetting::query()->where('name', 'default')->first();
                    $decision = ['level' => 'N', 'main' => null, 'alternative' => null];
                    $prompt = config('match_scenarios.prompt');
                    if (($settings?->rules['scenario_version'] ?? 0) >= 7) {
                        $decision = ['level' => 'N', 'rule_version' => $settings->rules['scenario_version'],
                            'main' => ['market' => 'match', 'selection' => 'draw'],
                            'alternative' => ['market' => '2.5', 'selection' => 'under']];
                        $prompt = $settings->system_prompt;
                    }
                    $result = $writer->write(['purpose' => 'connectivity_self_test', 'markets' => [],
                        'data_gaps' => ['Self-test only: no real fixture, prices or volume supplied.']], $decision,
                        $prompt.' This is a non-publishing connectivity self-test with placeholder selections, not an analysis of a real match. Do not invent evidence.');
                    $primaryPassed = $result['provider'] === $writer->provider();
                    $success = $primaryPassed && $status['storage_ready'];
                    $status['api_test'] = $primaryPassed ? 'passed' : 'fallback_only';
                    $status['api_provider'] = $result['provider'];
                    $status['hybrid_json_valid'] = true;
                } catch (Throwable $error) {
                    $status['api_test'] = 'failed';
                    $status['failure_code'] = preg_match('/^(?:provider_http_[1-5][0-9]{2}|provider_unavailable|fallback_unavailable|provider_invalid_response|invalid_content|decision_mismatch|invalid_localization)$/', $error->getMessage())
                        ? $error->getMessage() : 'provider_check_failed';
                }
            }
        }
        $this->line(json_encode($status, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

        return $success ? self::SUCCESS : self::FAILURE;
    }
}
