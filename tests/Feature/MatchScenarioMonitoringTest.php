<?php

namespace Tests\Feature;

use App\Jobs\GenerateMatchScenario;
use App\Models\MatchScenario;
use App\Models\MatchScenarioSetting;
use App\Services\CustomerAuthService;
use App\Services\MatchScenarioData;
use App\Services\MatchScenarioRules;
use App\Services\MatchScenarioWriter;
use Carbon\CarbonImmutable;
use Database\Factories\CustomerFactory;
use Database\Factories\MatchScenarioFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MatchScenarioMonitoringTest extends TestCase
{
    use RefreshDatabase;

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_empty_page_has_a_calm_localized_indicator_and_genuine_view_check_timestamp(string $locale): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        config(['match_scenarios.enabled' => true]);
        Cache::put('MatchScenarios:dispatch', ['state' => 'completed', 'at' => now()->timestamp], 60);

        $this->get(route('scenarios.'.$locale))->assertSee($locale === 'ka' ? 'ბაზრის მონიტორინგი მიმდინარეობს' : 'Monitoring market conditions')
            ->assertSee('scenario-monitoring-dot')->assertSee('prefers-reduced-motion:reduce', false);
        $response = $this->getJson(route('scenarios.'.$locale))->assertJsonPath('has_more', false);
        $this->assertStringContainsString($locale === 'ka' ? 'ხედვები ბოლოს შემოწმდა' : 'Views last checked', $response->json('html'));
    }

    public function test_disabled_or_stale_pipeline_never_claims_active_market_monitoring(): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        config(['match_scenarios.enabled' => false]);
        Cache::put('MatchScenarios:dispatch', ['state' => 'completed', 'at' => now()->timestamp], 60);

        $this->get(route('scenarios.en'))->assertSee('Awaiting upcoming analytical views')->assertDontSee('Monitoring market conditions');
        config(['match_scenarios.enabled' => true]);
        Cache::put('MatchScenarios:dispatch', ['state' => 'completed', 'at' => now()->subMinutes(10)->timestamp], 60);
        $this->get(route('scenarios.en'))->assertSee('Awaiting upcoming analytical views');
        $this->get(route('scenarios.en', ['archive' => 1]))->assertSee('No archived views')->assertDontSee('scenario-monitoring-dot"', false);
    }

    public function test_dispatch_records_its_actual_heartbeat_even_when_disabled_and_sends_no_model_call(): void
    {
        config(['match_scenarios.enabled' => false]);
        Http::preventStrayRequests();

        $this->artisan('scenarios:dispatch')->assertSuccessful();

        $heartbeat = Cache::get('MatchScenarios:dispatch');
        $this->assertSame('disabled', $heartbeat['state']);
        $this->assertSame(0, $heartbeat['counts']['queued']);
        Http::assertNothingSent();
    }

    public function test_lazio_diagnosis_reports_timing_volume_and_failure_without_changing_rows_or_calling_claude(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'private-test-key']);
        Bus::fake([GenerateMatchScenario::class]);
        Http::preventStrayRequests();
        DB::table('football_matches')->insert(['unique_key' => 'lazio', 'team1' => 'Lazio', 'team2' => 'Roma', 'tournament' => 'Italian Serie A',
            'betfair_match_id' => 'bf-lazio', 'start_timestamp' => now()->addMinutes(30)->timestamp, 'result_status' => 'Prematch',
            'payload' => '{}', 'created_at' => now(), 'updated_at' => now()]);
        $this->mock(MatchScenarioData::class)->shouldReceive('build')->once()->andReturn(['league' => 'Italian Serie A', 'country' => 'Italy', 'matched_total' => 232646, 'data_gaps' => []]);
        $before = DB::table('match_scenario_settings')->count();

        $this->artisan('scenarios:diagnose', ['--match' => 'Lazio'])->expectsOutputToContain('"stage_due":"outside_generation_windows","matched_total":232646')
            ->doesntExpectOutputToContain('private-test-key')->assertSuccessful();

        $this->assertDatabaseCount('match_scenarios', 0);
        $this->assertDatabaseCount('match_scenario_settings', $before);
        Bus::assertNotDispatched(GenerateMatchScenario::class);
        Http::assertNothingSent();
    }

    public function test_tbilisi_match_with_monitor_volume_generates_once_at_five_minutes_and_publishes_when_ready(): void
    {
        $this->travelTo(CarbonImmutable::parse('2026-12-14 20:00:00', 'Asia/Tbilisi')->utc());
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key', 'services.football_match_cache' => false]);
        $settings = MatchScenarioSetting::current();
        $settings->fill(['system_prompt' => MatchScenarioRules::VERSION_SIX_SYSTEM_PROMPT,
            'rules' => MatchScenarioRules::versionSixRules($settings->rules)])->save();
        $kickoff = CarbonImmutable::parse('2026-12-14 21:00:00', 'Asia/Tbilisi')->timestamp;
        DB::table('football_matches')->insert(['unique_key' => 'gaziantep-test', 'team1' => 'Gaziantep FK', 'team2' => 'Besiktas',
            'tournament' => 'Turkish Super Lig', 'betfair_match_id' => 'gaziantep-test', 'start_timestamp' => $kickoff,
            'result_status' => 'Prematch', 'payload' => '{}']);
        foreach (['Gaziantep' => 4500, 'The Draw' => 2500, 'Besiktas' => 26000] as $name => $volume) {
            DB::table('football_markets')->insert(['selection_key' => hash('sha256', $name), 'football_match_unique_key' => 'gaziantep-test',
                'market_id' => 'match-odds', 'market_type' => 'MATCH_ODDS', 'runner' => $name, 'runner_id' => $name,
                'payload' => json_encode(['marketId' => 'match-odds', 'marketType' => 'MATCH_ODDS', 'runnerId' => $name,
                    'runner' => $name, 'backOdds' => $name === 'Besiktas' ? 1.52 : 6.8, 'matched' => $volume])]);
        }
        foreach (['Over 2.5' => 172, 'Under 2.5' => 172] as $name => $volume) {
            DB::table('football_markets')->insert(['selection_key' => hash('sha256', $name), 'football_match_unique_key' => 'gaziantep-test',
                'market_id' => 'total-goals', 'market_type' => 'OVER_UNDER_25', 'runner' => $name, 'runner_id' => $name,
                'payload' => json_encode(['marketId' => 'total-goals', 'marketType' => 'OVER_UNDER_25', 'runnerId' => $name,
                    'runner' => $name, 'backOdds' => 2.1, 'matched' => $volume])]);
        }
        Bus::fake([GenerateMatchScenario::class]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => function ($request) {
            $input = json_decode($request['messages'][0]['content'], true);
            $this->assertSame(33000, $input['evidence']['matched_total']);
            $this->assertSame(172, $input['evidence']['markets']['2.5']['over']['volume_amount']);
            $this->assertSame(172, $input['evidence']['markets']['2.5']['under']['volume_amount']);
            $content = $input['output_contract'];
            foreach (['main_scenario', 'alternative_scenario'] as $field) {
                $content[$field]['label'] = ['ka' => 'მატჩის სცენარი', 'en' => 'Match scenario'];
            }
            $content += ['reasons' => ['ka' => ['პირველი მიზეზი.', 'მეორე მიზეზი.'], 'en' => ['First reason.', 'Second reason.']],
                'risk' => ['ka' => 'მაღალი რისკი.', 'en' => 'High risk.'], 'change_note' => null];

            return Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]]);
        }]);
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('match_scenarios', 0);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 20:47:00', 'Asia/Tbilisi')->utc());
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('match_scenarios', 0);
        $this->travelTo(CarbonImmutable::parse('2026-12-14 20:55:00', 'Asia/Tbilisi')->utc());
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $final = MatchScenario::query()->where('stage', 'final')->firstOrFail();
        $this->assertSame('2026-12-14 16:55', $final->publish_at->utc()->format('Y-m-d H:i'));
        (new GenerateMatchScenario($final->id))->handle(app(MatchScenarioWriter::class));
        $this->assertSame('ready', $final->fresh()->status);
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        (new GenerateMatchScenario($final->id))->handle(app(MatchScenarioWriter::class));
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $this->travelTo(CarbonImmutable::parse('2026-12-14 20:55:00', 'Asia/Tbilisi')->utc());
        $this->getJson(route('scenarios.en'))->assertSee('Final Verdict')->assertSee('data-scenario-id=\"'.$final->id.'\"', false);
        Http::assertSentCount(1);
    }

    public function test_overlapping_timer_and_global_scheduler_do_not_dispatch_the_same_batch_twice(): void
    {
        $lock = Cache::lock('MatchScenarios:dispatch:working', 300);
        $lock->get();
        Bus::fake([GenerateMatchScenario::class]);
        try {
            $this->artisan('scenarios:dispatch')->expectsOutputToContain('already running')->assertSuccessful();
            Bus::assertNotDispatched(GenerateMatchScenario::class);
        } finally {
            $lock->release();
        }
    }

    public function test_provider_auth_error_is_saved_as_a_safe_failure_code_for_pipeline_diagnosis(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['error' => 'private-provider-response'], 401)]);
        $scenario = MatchScenarioFactory::new()->create(['stage' => 'final', 'kickoff_at' => now()->addMinutes(5), 'publish_at' => now()]);
        try {
            (new GenerateMatchScenario($scenario->id))->handle(app(MatchScenarioWriter::class));
            $this->fail('The rejected credential must not publish an analysis.');
        } catch (\RuntimeException $error) {
            $this->assertSame('provider_http_401', $error->getMessage());
        }

        $this->assertSame('provider_http_401', $scenario->fresh()->failure_code);
        $this->assertSame('failed', $scenario->fresh()->status);
        $this->assertNull($scenario->fresh()->content);
    }
}
