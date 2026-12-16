<?php

namespace App\Console\Commands;

use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioRules;
use Illuminate\Console\Command;

class UpdateScenarioDoubleDrift extends Command
{
    protected $signature = 'scenarios:double-drift {--apply} {--check} {--export} {--restore= : Base64-encoded settings backup}';

    public const D3_INSTRUCTION = '- D3 (Double Drift): Leader volume >60% and either confirmed rises on both providers, or Betfair odds rising with no valid Pinnacle drop observation and no confirmed Pinnacle fall. The no-drop case is a classification fallback, not proof of Pinnacle rising or unchanged.';

    protected $description = 'Enable the supplied Betfair-rise/no-Pinnacle-drop D3 fallback';

    public function handle(): int
    {
        $settings = MatchScenarioSetting::query()->where('name', 'default')->firstOrFail();
        if ($this->option('check')) {
            $matches = ($settings->rules['d3_no_drop_fallback'] ?? false) === true
                && ($settings->rules['levels']['D3'] ?? []) === ['all' => [['share', '>', 60], ['double_drift', '=', true]]]
                && str_contains($settings->system_prompt, self::D3_INSTRUCTION);
            $this->line(json_encode(['d3_no_drop_fallback_verified' => $matches,
                'priority' => $settings->rules['priority'] ?? [],
                'missing_pinnacle_movement_is_confirmed_rise' => false], JSON_THROW_ON_ERROR));

            return $matches ? self::SUCCESS : self::FAILURE;
        }
        if ($this->option('export')) {
            $this->line(json_encode(['system_prompt' => $settings->system_prompt, 'rules' => $settings->rules], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));

            return self::SUCCESS;
        }
        if ($this->option('restore')) {
            $backup = json_decode(base64_decode($this->option('restore'), true), true, flags: JSON_THROW_ON_ERROR);
            if (! is_string($backup['system_prompt'] ?? null) || ! is_array($backup['rules'] ?? null)) {
                $this->error('Invalid settings backup.');

                return self::FAILURE;
            }
            $settings->update(['system_prompt' => $backup['system_prompt'], 'rules' => $backup['rules']]);
            $this->info('Previous scenario instruction and policy restored.');

            return self::SUCCESS;
        }
        if (! $this->option('apply')) {
            $this->info('No changes made. Use --apply to enable the D3 no-drop fallback.');

            return self::SUCCESS;
        }
        $rules = $settings->rules;
        if (($rules['scenario_version'] ?? 0) < 7) {
            $this->error('Install the scenario-only output policy before this D3 update.');

            return self::FAILURE;
        }
        $prompt = preg_replace('/^- D3 \(Double Drift\):[^\r\n]*/m', self::D3_INSTRUCTION, $settings->system_prompt, 1, $replaced);
        if ($replaced !== 1) {
            $this->error('Expected one D3 instruction; no settings changed.');

            return self::FAILURE;
        }
        $rules['d3_no_drop_fallback'] = true;
        $rules['levels']['D3'] = ['all' => [['share', '>', 60], ['double_drift', '=', true]]];
        MatchScenarioRules::validateRules($rules);
        $settings->update(['system_prompt' => $prompt, 'rules' => $rules]);
        $this->info('D3 fallback applied. Other prompt sections, priorities, thresholds and scenario-only output are preserved.');

        return self::SUCCESS;
    }
}
