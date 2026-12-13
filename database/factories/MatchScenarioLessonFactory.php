<?php

namespace Database\Factories;

use App\Models\MatchScenarioLesson;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<MatchScenarioLesson>
 */
class MatchScenarioLessonFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return ['sport' => 'football', 'event_id' => (string) fake()->unique()->numberBetween(100000, 99999999),
            'stage' => 'final', 'level' => 'B', 'home' => 'Liverpool', 'away' => 'Leeds', 'league' => 'Premier League',
            'kickoff_at' => now()->subDay(), 'analysis_snapshot' => ['sport' => 'football', 'event_id' => 'factory-event', 'home' => 'Liverpool', 'away' => 'Leeds', 'league' => 'Premier League', 'kickoff' => now()->subDay()->timestamp, 'decision' => ['main' => ['market' => 'match', 'selection' => 'home']]],
            'status' => 'awaiting_result'];
    }
}
