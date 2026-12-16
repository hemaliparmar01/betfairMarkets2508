<?php

namespace Tests\Feature;

use App\Jobs\ReviewMatchScenario;
use App\Models\MatchResultMapping;
use App\Models\MatchScenarioLesson;
use App\Models\MatchScenarioSetting;
use App\Services\CustomerAuthService;
use App\Services\MatchScenarioResult;
use App\Services\MatchScenarioResultSource;
use App\Services\MatchScenarioReviewWriter;
use Carbon\CarbonImmutable;
use Database\Factories\CustomerFactory;
use Database\Factories\MatchScenarioFactory;
use Database\Factories\MatchScenarioLessonFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MatchScenarioReviewTest extends TestCase
{
    use RefreshDatabase;

    private function snapshot(array $selection = ['market' => 'match', 'selection' => 'home']): array
    {
        return ['sport' => 'football', 'event_id' => 'bf123', 'home' => 'Liverpool', 'away' => 'Leeds', 'league' => 'Premier League',
            'kickoff' => now()->subDay()->timestamp, 'level' => 'B', 'stage' => 'final',
            'decision' => ['main' => $selection, 'alternative' => null], 'evidence' => ['markets' => [], 'data_gaps' => []]];
    }

    private function fixture(array $snapshot, array $payload, array $overrides = []): void
    {
        DB::table('football_matches')->insert(array_replace(['unique_key' => uniqid('test-fixture-', true), 'betfair_match_id' => $snapshot['event_id'],
            'sports_api_pro_match_id' => null, 'team1' => $snapshot['home'], 'team2' => $snapshot['away'], 'tournament' => $snapshot['league'],
            'start_timestamp' => $snapshot['kickoff'], 'result_status' => 'Finished', 'payload' => json_encode(['result_status' => 'Finished'] + $payload),
            'created_at' => now(), 'updated_at' => now()], $overrides));
    }

    private function explanation(bool $correct = false): array
    {
        return ['was_correct' => $correct, 'why' => 'The home win scenario did not match the draw.',
            'lesson_learned' => 'One result does not prove that the rules need changing.',
            'suggested_rule_update' => 'Review cases with rising Betfair odds before proposing a threshold change.'];
    }

    #[TestWith(['double_chance', '1X', 0, 0, true])]
    #[TestWith(['double_chance', '1X', 0, 1, false])]
    #[TestWith(['double_chance', 'X2', 0, 1, true])]
    #[TestWith(['double_chance', 'X2', 1, 0, false])]
    #[TestWith(['match', 'home', 0, 0, false])]
    #[TestWith(['match', 'draw', 0, 0, true])]
    #[TestWith(['match', 'away', 1, 2, true])]
    #[TestWith(['2.5', 'over', 2, 1, true])]
    #[TestWith(['2.5', 'under', 2, 1, false])]
    #[TestWith(['btts', 'yes', 2, 1, true])]
    #[TestWith(['btts', 'no', 2, 0, true])]
    public function test_confirmed_regulation_result_is_settled_by_code(string $market, string $selection, int $home, int $away, bool $expected): void
    {
        $snapshot = $this->snapshot(compact('market', 'selection'));
        $this->fixture($snapshot, ['home_score_data' => ['normaltime' => $home], 'away_score_data' => ['normaltime' => $away]]);

        $result = app(MatchScenarioResult::class)->find($snapshot);

        $this->assertSame($expected, $result['was_correct']);
        $this->assertSame(['home' => $home, 'away' => $away], $result['final_score']);
    }

    #[TestWith([['home_score' => 1, 'away_score' => 0, 'minutes_status' => 'After extra time']])]
    #[TestWith([['home_score' => null, 'away_score' => 0]])]
    #[TestWith([['home_score' => 0, 'away_score' => 0, 'minutes_status' => 'Cancelled']])]
    public function test_uncertain_or_cancelled_results_do_not_become_losses(array $payload): void
    {
        $snapshot = $this->snapshot();
        $this->fixture($snapshot, $payload);

        $this->assertNull(app(MatchScenarioResult::class)->find($snapshot));
    }

    public function test_regulation_draw_is_not_replaced_by_an_extra_time_win(): void
    {
        $snapshot = $this->snapshot(['market' => 'match', 'selection' => 'draw']);
        $this->fixture($snapshot, ['minutes_status' => 'After extra time', 'home_score' => 2, 'away_score' => 1,
            'home_score_data' => ['normaltime' => 1], 'away_score_data' => ['normaltime' => 1]]);

        $result = app(MatchScenarioResult::class)->find($snapshot);

        $this->assertTrue($result['was_correct']);
        $this->assertSame(['home' => 1, 'away' => 1], $result['final_score']);
    }

    public function test_fuzzy_mapping_preserves_team_identity_and_uses_existing_confirmed_database_scores(): void
    {
        $snapshot = array_replace($this->snapshot(), ['home' => 'Man City', 'away' => 'Leeds']);
        $this->fixture($snapshot, ['home_score_data' => ['normaltime' => 2], 'away_score_data' => ['normaltime' => 1]],
            ['betfair_match_id' => null, 'sports_api_pro_match_id' => '789', 'team1' => 'Manchester City', 'team2' => 'Leeds United']);

        $result = app(MatchScenarioResult::class)->find($snapshot);

        $this->assertTrue($result['was_correct']);
        $this->assertDatabaseHas('match_result_mappings', ['betfair_match_id' => 'bf123', 'provider_match_id' => '789', 'method' => 'fuzzy']);
    }

    public function test_fuzzy_mapping_rejects_multiple_possible_events(): void
    {
        $snapshot = $this->snapshot();
        foreach (['789', '790'] as $providerId) {
            $this->fixture($snapshot, ['home_score_data' => ['normaltime' => 0], 'away_score_data' => ['normaltime' => 0]],
                ['betfair_match_id' => null, 'sports_api_pro_match_id' => $providerId]);
        }

        $this->assertNull(app(MatchScenarioResult::class)->find($snapshot));
        $this->assertDatabaseCount('match_result_mappings', 0);
    }

    public function test_provider_score_is_saved_only_after_ids_names_kickoff_and_finished_status_match(): void
    {
        config(['match_scenarios.results_api_key' => 'test-sports-key']);
        $snapshot = $this->snapshot();
        $this->fixture($snapshot, ['result_status' => 'Live'], ['sports_api_pro_match_id' => '789', 'result_status' => 'Live']);
        $source = $this->partialMock(MatchScenarioResultSource::class);
        $source->shouldReceive('fetchFootball')->once()->with('789')->andReturn(['data' => ['id' => 789,
            'startTimestamp' => $snapshot['kickoff'], 'homeTeam' => ['name' => 'Liverpool'], 'awayTeam' => ['name' => 'Leeds'],
            'status' => ['type' => 'finished', 'code' => 100, 'description' => 'Ended'],
            'homeScore' => ['current' => 2], 'awayScore' => ['current' => 1]]]);

        $result = app(MatchScenarioResult::class)->find($snapshot);

        $this->assertTrue($result['was_correct']);
        $this->assertSame(2, MatchResultMapping::query()->first()->result['home_score']);
    }

    public function test_daily_capture_prefers_final_verdict_is_idempotent_and_lessons_survive_archive_cleanup(): void
    {
        config(['match_scenarios.enabled' => true]);
        Bus::fake([ReviewMatchScenario::class]);
        $base = ['event_id' => 'bf123', 'status' => 'ready', 'kickoff_at' => now()->subDay(), 'publish_at' => now()->subDay()->subMinutes(5),
            'expires_at' => now()->subMinute()];
        MatchScenarioFactory::new()->create($base + ['stage' => 'preliminary']);
        $final = MatchScenarioFactory::new()->create($base + ['stage' => 'final']);

        $this->artisan('scenarios:review-results')->assertSuccessful();
        $this->artisan('scenarios:review-results')->assertSuccessful();
        $this->artisan('scenarios:dispatch')->assertSuccessful();

        $this->assertDatabaseCount('lessons_learned', 1);
        $lesson = MatchScenarioLesson::query()->first();
        $this->assertSame('final', $lesson->stage);
        $this->assertSame($final->decision, $lesson->analysis_snapshot['decision']);
        $this->assertNull($lesson->match_scenario_id);
        $this->assertDatabaseCount('match_scenarios', 0);
        Bus::assertDispatched(ReviewMatchScenario::class);
    }

    public function test_review_saves_one_english_response_and_never_changes_the_rules(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        $snapshot = $this->snapshot();
        $this->fixture($snapshot, ['home_score_data' => ['normaltime' => 0], 'away_score_data' => ['normaltime' => 0]]);
        $settings = MatchScenarioSetting::current();
        $lesson = MatchScenarioLessonFactory::new()->create(['event_id' => 'bf123', 'analysis_snapshot' => $snapshot]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->explanation())]]])]);
        $job = new ReviewMatchScenario($lesson->id);

        $job->handle(app(MatchScenarioResult::class), app(MatchScenarioReviewWriter::class));
        $job->handle(app(MatchScenarioResult::class), app(MatchScenarioReviewWriter::class));

        $this->assertSame($this->explanation(), $lesson->fresh()->content);
        $this->assertSame('ready', $lesson->fresh()->status);
        $this->assertSame($settings->rules, $settings->fresh()->rules);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => json_decode($request['messages'][0]['content'], true)['language'] === 'en');
    }

    public function test_missing_results_do_not_call_claude_and_are_pending(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        $lesson = MatchScenarioLessonFactory::new()->create(['analysis_snapshot' => $this->snapshot()]);

        (new ReviewMatchScenario($lesson->id))->handle(app(MatchScenarioResult::class), app(MatchScenarioReviewWriter::class));

        $this->assertSame('awaiting_result', $lesson->fresh()->status);
        $this->assertSame(0, $lesson->fresh()->attempts);
        Http::assertNothingSent();
    }

    public function test_review_cannot_change_the_calculated_correctness(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->explanation(true))]]])]);
        $this->expectException(\RuntimeException::class);

        app(MatchScenarioReviewWriter::class)->write($this->snapshot(), ['was_correct' => false, 'final_score' => ['home' => 0, 'away' => 0]]);
    }

    public function test_final_card_priority_applies_before_pagination_and_does_not_expose_unpublished_finals(): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        MatchScenarioFactory::new()->count(41)->create(['status' => 'ready', 'kickoff_at' => now()->addMinutes(2), 'home' => 'Preliminary Club']);
        MatchScenarioFactory::new()->create(['status' => 'ready', 'stage' => 'final', 'publish_at' => now(), 'kickoff_at' => now()->addMinutes(5), 'home' => 'Priority Final Club']);
        MatchScenarioFactory::new()->create(['status' => 'ready', 'stage' => 'final', 'publish_at' => now()->addMinutes(10), 'kickoff_at' => now()->addMinutes(15), 'home' => 'Not Published Club']);

        $this->get(route('scenarios.en'))->assertSeeInOrder(['Priority Final Club', 'Preliminary Club'])->assertDontSee('Not Published Club');
    }

    public function test_daily_review_uses_georgia_calendar_cutoff_and_does_not_capture_todays_matches_early(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 03:00:00', 'Asia/Tbilisi'));
        Bus::fake([ReviewMatchScenario::class]);
        config(['match_scenarios.enabled' => true]);
        MatchScenarioFactory::new()->create(['event_id' => 'yesterday', 'status' => 'ready', 'kickoff_at' => now()->subHours(4), 'publish_at' => now()->subHours(5)]);
        MatchScenarioFactory::new()->create(['event_id' => 'today', 'status' => 'ready', 'kickoff_at' => now()->subHour(), 'publish_at' => now()->subHours(2)]);

        $this->artisan('scenarios:review-results')->assertSuccessful();

        $this->assertDatabaseHas('lessons_learned', ['event_id' => 'yesterday']);
        $this->assertDatabaseMissing('lessons_learned', ['event_id' => 'today']);
        Bus::assertDispatched(ReviewMatchScenario::class, fn (ReviewMatchScenario $job): bool => $job->queue === 'match-scenario-reviews');
    }

    public function test_wrong_provider_fixture_or_pending_status_is_not_saved_as_a_result(): void
    {
        config(['match_scenarios.results_api_key' => 'test-key']);
        $snapshot = $this->snapshot();
        $this->fixture($snapshot, ['result_status' => 'Live'], ['sports_api_pro_match_id' => '789', 'result_status' => 'Live']);
        $source = $this->partialMock(MatchScenarioResultSource::class);
        $source->shouldReceive('fetchFootball')->once()->andReturn(['data' => ['id' => 789, 'startTimestamp' => $snapshot['kickoff'],
            'homeTeam' => ['name' => 'Liverpool Women'], 'awayTeam' => ['name' => 'Leeds'], 'status' => ['type' => 'finished', 'code' => 100],
            'homeScore' => ['current' => 4], 'awayScore' => ['current' => 0]]]);

        $this->assertNull(app(MatchScenarioResult::class)->find($snapshot));
        $this->assertNull(MatchResultMapping::query()->first()->result);
    }

    public function test_failed_review_is_retained_without_provider_error_secrets_or_automatic_rule_edits(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'secret-test-only']);
        $snapshot = $this->snapshot();
        $this->fixture($snapshot, ['home_score_data' => ['normaltime' => 0], 'away_score_data' => ['normaltime' => 0]]);
        $lesson = MatchScenarioLessonFactory::new()->create(['analysis_snapshot' => $snapshot]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['error' => 'secret-provider-body'], 401)]);

        (new ReviewMatchScenario($lesson->id))->handle(app(MatchScenarioResult::class), app(MatchScenarioReviewWriter::class));

        $this->assertSame('failed', $lesson->fresh()->status);
        $this->assertSame('review_generation_failed', $lesson->fresh()->failure_code);
        $this->assertSame(1, $lesson->fresh()->attempts);
        $this->assertStringNotContainsString('secret-', $lesson->fresh()->toJson());
    }

    public function test_admin_english_history_is_protected_filterable_and_escapes_generated_text(): void
    {
        $this->withoutVite();
        $url = route('admin.scenarios.lessons');
        $this->get($url)->assertRedirect(route('admin.logins.index'));
        $this->actingAs(CustomerFactory::new()->create(), 'customers');
        $this->getJson($url)->assertUnauthorized();
        $this->actingAs(UserFactory::new()->create(), 'web');
        MatchScenarioLessonFactory::new()->create(['status' => 'ready', 'was_correct' => false,
            'content' => array_replace($this->explanation(), ['why' => '<script>alert(1)</script>']),
            'result_snapshot' => ['final_score' => ['home' => 0, 'away' => 0], 'score_basis' => '90_minutes_including_stoppage']]);
        MatchScenarioLessonFactory::new()->create(['home' => 'Old Hidden Club', 'kickoff_at' => now()->subDays(20)]);

        $this->get($url.'?days=14')->assertSee('Post-Match Analysis')->assertDontSee('Claude Opus 5.5')->assertSee('Lesson Learned')
            ->assertSee('<script>alert(1)</script>')->assertDontSee('<script>alert(1)</script>', false)->assertDontSee('Old Hidden Club');
        $this->getJson($url.'?days=500')->assertUnprocessable();
    }
}
