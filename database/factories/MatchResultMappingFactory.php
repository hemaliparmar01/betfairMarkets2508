<?php

namespace Database\Factories;

use App\Models\MatchResultMapping;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MatchResultMapping>
 */
class MatchResultMappingFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['sport' => 'football', 'betfair_match_id' => (string) fake()->unique()->numberBetween(100000, 99999999),
            'provider' => 'sports-api-pro', 'provider_match_id' => (string) fake()->unique()->numberBetween(100000, 99999999),
            'method' => 'existing_id', 'home' => 'Liverpool', 'away' => 'Leeds', 'kickoff_at' => now()->subDay()];
    }
}
