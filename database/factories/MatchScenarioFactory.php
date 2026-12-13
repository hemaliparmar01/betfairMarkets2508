<?php

namespace Database\Factories;

use App\Models\MatchScenario;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<MatchScenario> */
class MatchScenarioFactory extends Factory
{
    public function definition(): array
    {
        return ['sport' => 'football', 'event_id' => (string) fake()->unique()->numberBetween(1000000, 99999999), 'stage' => 'preliminary', 'status' => 'pending',
            'home' => fake()->city().' FC', 'away' => fake()->city().' FC', 'league' => 'Test Cup', 'kickoff_at' => now()->addHour(),
            'publish_at' => now(), 'expires_at' => now()->addHour()->addDays(5), 'level' => 'N',
            'decision' => ['level' => 'N', 'main' => null, 'alternative' => null], 'evidence' => ['markets' => [], 'data_gaps' => []],
            'settings_snapshot' => ['system_prompt' => config('match_scenarios.prompt'), 'rules' => config('match_scenarios.rules')]];
    }
}
