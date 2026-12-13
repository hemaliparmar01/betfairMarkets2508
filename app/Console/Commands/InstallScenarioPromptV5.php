<?php

namespace App\Console\Commands;

use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioRules;
use Illuminate\Console\Command;

class InstallScenarioPromptV5 extends Command
{
    protected $signature = 'scenarios:prompt-v5 {--apply} {--export} {--restore= : Base64-encoded settings backup}';

    protected $description = 'Install the supplied Version 5 system instruction and scenario-selection policy';

    public function handle(): int
    {
        $settings = MatchScenarioSetting::query()->where('name', 'default')->firstOrFail();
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
            $this->info('No changes made. Use --apply to replace the Admin System Instruction with Version 5.');

            return self::SUCCESS;
        }
        $rules = MatchScenarioRules::upgradeLegacyRules($settings->rules);
        $rules['scenario_version'] = 5;
        $settings->update(['system_prompt' => MatchScenarioRules::FINAL_SYSTEM_PROMPT, 'rules' => $rules]);
        $this->info('Admin System Instruction replaced with the supplied Version 5 text; scenario policy enabled.');

        return self::SUCCESS;
    }
}
