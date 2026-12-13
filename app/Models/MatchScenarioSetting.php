<?php

namespace App\Models;

use App\Services\MatchScenarioRules;
use Database\Factories\MatchScenarioSettingFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class MatchScenarioSetting extends Model
{
    /** @use HasFactory<MatchScenarioSettingFactory> */
    use HasFactory;

    protected $guarded = [];

    protected function casts(): array
    {
        return ['rules' => 'array'];
    }

    public static function current(): self
    {
        $settings = self::query()->firstOrCreate(['name' => 'default'], ['system_prompt' => config('match_scenarios.prompt')."\n\n".MatchScenarioRules::PROMPT, 'rules' => config('match_scenarios.rules')]);
        $rules = MatchScenarioRules::upgradeLegacyRules($settings->rules);
        if ($rules !== $settings->rules) {
            $settings->fill(['rules' => $rules, 'system_prompt' => $settings->system_prompt."\n\n".MatchScenarioRules::PROMPT]);
        }

        return $settings;
    }
}
