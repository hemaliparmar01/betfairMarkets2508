<?php

namespace Database\Factories;

use App\Models\MatchScenarioSetting;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MatchScenarioSetting> */
class MatchScenarioSettingFactory extends Factory
{
    public function definition(): array
    {
        return ['name' => 'default', 'system_prompt' => config('match_scenarios.prompt'), 'rules' => config('match_scenarios.rules')];
    }
}
