<?php

namespace Tests\Feature;

use App\Jobs\GenerateMatchScenario;
use App\Models\MatchScenario;
use App\Models\MatchScenarioSetting;
use App\Services\CustomerAuthService;
use App\Services\MatchScenarioData;
use App\Services\MatchScenarioRules;
use App\Services\MatchScenarioWriter;
use Database\Factories\CustomerFactory;
use Database\Factories\MatchScenarioFactory;
use Database\Factories\UserFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MatchScenariosTest extends TestCase
{
    use RefreshDatabase;

    private function evidence(float $share = 85, ?float $back = -6, ?float $pinnacle = -5, float $price = 1.8): array
    {
        return ['markets' => ['match' => ['home' => ['volume_pct' => $share, 'betfair' => ['pct_change' => $back, 'current_odds' => $price],
            'pinnacle' => ['pct_change' => $pinnacle, 'current_odds' => $price]], 'away' => ['volume_pct' => 100 - $share,
                'betfair' => ['pct_change' => 5], 'pinnacle' => ['pct_change' => 4]]]]];
    }

    #[TestWith([73.9, 0.001, 0.002, 1.8, 'D3'])]
    #[TestWith([85, 5, 1, 1.45, 'D3'])]
    #[TestWith([85, 5.001, 1, 1.45, 'D1'])]
    #[TestWith([91, 0.1, 0.1, 1.8, 'D2'])]
    #[TestWith([90, 0.1, 0.1, 1.8, 'D3'])]
    #[TestWith([60, 0.1, 0.1, 1.8, 'N'])]
    #[TestWith([60.001, 0.00001, 0.00001, 1.8, 'D3'])]
    #[TestWith([73.9, 0, 1, 1.8, 'C'])]
    #[TestWith([73.9, null, 1, 1.8, 'C'])]
    #[TestWith([73.9, 1, null, 1.8, 'C'])]
    #[TestWith([73.9, 1, -1, 1.8, 'E'])]
    public function test_double_drift_priority_and_confirmed_movement_boundaries(float $share, ?float $bf, ?float $pin, float $price, string $expected): void
    {
        $rules = MatchScenarioRules::versionSixRules(config('match_scenarios.rules'));
        $data = $this->evidence($share, $bf, $pin, $price);
        $data['markets']['btts']['yes'] = ['volume_pct' => 95, 'betfair' => ['pct_change' => -2], 'pinnacle' => ['pct_change' => -2]];
        $decision = app(MatchScenarioRules::class)->evaluate($data, $rules);
        $this->assertSame($expected, $decision['level']);
        $this->assertSame(6, $decision['rule_version']);
        if (in_array($expected, ['D2', 'D3'], true)) {
            $this->assertSame(['market' => 'match', 'selection' => 'draw'], $decision['main']);
            $this->assertSame(['market' => '2.5', 'selection' => 'under'], $decision['alternative']);
        }
    }

    public function test_version_six_installer_replaces_the_whole_instruction_and_enables_d3(): void
    {
        $settings = MatchScenarioSetting::current();
        $settings->system_prompt = 'obsolete instruction';
        $settings->save();
        $threshold = $settings->rules['minimum_volume'];
        $this->artisan('scenarios:prompt-v6', ['--apply' => true])->assertSuccessful();
        $settings->refresh();
        $this->assertSame(MatchScenarioRules::VERSION_SIX_SYSTEM_PROMPT, $settings->system_prompt);
        $this->assertStringNotContainsString('obsolete instruction', $settings->system_prompt);
        $this->assertSame(MatchScenarioRules::VERSION_SIX_PRIORITY, $settings->rules['priority']);
        $this->assertSame($threshold, $settings->rules['minimum_volume']);
        $decision = app(MatchScenarioRules::class)->evaluate($this->evidence(73.9, 1, 1), $settings->rules);
        $this->assertSame('D3', $decision['level']);
    }

    public function test_double_drift_bilingual_generation_retains_server_decision(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $data = $this->evidence(73.9, 1, 1);
        $decision = app(MatchScenarioRules::class)->evaluate($data, MatchScenarioRules::versionSixRules(config('match_scenarios.rules')));
        $content = $this->content(['level' => 'D3', 'main_scenario' => ['market' => '1X2', 'pick' => 'X', 'label' => ['ka' => 'ფრე', 'en' => 'Draw']],
            'alternative_scenario' => ['market' => 'OU_2.5', 'pick' => 'UNDER', 'label' => ['ka' => 'ნაკლები 2.5 გოლი', 'en' => 'Under 2.5 Goals']],
            'reasons' => ['en' => ['The favorite is vulnerable.', 'A draw is the main scenario.'], 'ka' => ['ფავორიტი დაუცველია.', 'მთავარი სცენარია ფრე.']]]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);
        $this->assertSame($content, app(MatchScenarioWriter::class)->write($data, $decision, MatchScenarioRules::VERSION_SIX_SYSTEM_PROMPT)['content']);
        Http::assertSent(fn ($request): bool => in_array('D3', $request['output_config']['format']['schema']['properties']['level']['enum'], true)
            && str_starts_with($request['system'], MatchScenarioRules::VERSION_SIX_SYSTEM_PROMPT));
    }

    #[TestWith([85, 6, 1, 1.8, 'D1', 'double_chance', 'X2', 'match', 'home'])]
    #[TestWith([92, 0, 0, 1.8, 'D2', 'match', 'draw', '2.5', 'under'])]
    #[TestWith([85, 0, 0, 1.45, 'F', '2.5', 'under', 'match', 'home'])]
    #[TestWith([70, 2, -2, 1.8, 'E', 'match', 'draw', 'btts', 'yes'])]
    #[TestWith([65, -2, -2, 1.8, 'A', 'match', 'home', '2.5', 'over'])]
    #[TestWith([85, 0, -2, 1.8, 'B', 'match', 'home', '2.5', 'over'])]
    #[TestWith([70, 2, 2, 1.8, 'C', '2.5', 'over', 'double_chance', '1X'])]
    #[TestWith([70, null, null, 1.8, 'N', 'match', 'home', '2.5', 'over'])]
    public function test_version_five_produces_two_direct_scenarios_without_changing_level_rules(float $share, ?float $bf, ?float $pin, float $price, string $level, string $mainMarket, string $mainPick, string $altMarket, string $altPick): void
    {
        $rules = config('match_scenarios.rules') + ['scenario_version' => 5];
        $decision = app(MatchScenarioRules::class)->evaluate($this->evidence($share, $bf, $pin, $price), $rules);
        $this->assertSame($level, $decision['level']);
        $this->assertSame(5, $decision['rule_version']);
        $this->assertSame(['market' => $mainMarket, 'selection' => $mainPick], $decision['main']);
        $this->assertSame(['market' => $altMarket, 'selection' => $altPick], $decision['alternative']);
    }

    public function test_version_five_final_d2_restriction_takes_precedence_over_conflicting_totals_override(): void
    {
        $data = $this->evidence(92, 0, 0);
        $data['markets']['btts']['yes'] = ['volume_pct' => 81, 'betfair' => ['pct_change' => -2], 'pinnacle' => ['pct_change' => -3]];
        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules') + ['scenario_version' => 5]);
        $this->assertSame('D2', $decision['level']);
        $this->assertSame(['market' => 'match', 'selection' => 'draw'], $decision['main']);
        $this->assertSame(['market' => '2.5', 'selection' => 'under'], $decision['alternative']);
        $this->assertNotNull($decision['alternative']);
    }

    #[TestWith(['en', 'A'])]
    #[TestWith(['ka', 'B'])]
    #[TestWith(['en', 'C'])]
    #[TestWith(['ka', 'D1'])]
    #[TestWith(['en', 'D2'])]
    #[TestWith(['ka', 'E'])]
    #[TestWith(['en', 'D3'])]
    #[TestWith(['ka', 'D3'])]
    public function test_card_mockup_renders_localized_values_and_semantic_hierarchy(string $locale, string $level): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $content = $this->content(['main_scenario' => ['market' => '1X2', 'pick' => 'X', 'label' => ['ka' => 'ფრე (X)', 'en' => 'Draw (X)']],
            'alternative_scenario' => ['market' => 'OU_2.5', 'pick' => 'UNDER', 'label' => ['ka' => 'ნაკლები 2.5 გოლი', 'en' => 'Under 2.5 Goals']]]);
        $content['reasons'] = ['en' => ['A draw is the main scenario.', 'A low-scoring game is an alternative.'],
            'ka' => ['მთავარი სცენარია ფრე.', 'ალტერნატივაა დაბალგოლიანი თამაში.']];
        MatchScenarioFactory::new()->create(['status' => 'ready', 'level' => $level, 'content' => $content]);
        $html = $this->get(route('scenarios.'.$locale))->assertOk()->getContent();
        $document = new \DOMDocument;
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $article = $xpath->query('//article[contains(@class,"match-card")]')->item(0);
        $this->assertNotNull($article);
        $this->assertSame(1, $xpath->query('.//strong[contains(@class,"scenario-main-value")]', $article)->length);
        $this->assertSame(1, $xpath->query('.//time[@datetime]', $article)->length);
        $this->assertSame(2, $xpath->query('.//ul[@class="reasons-list"]/li', $article)->length);
        $this->assertSame($locale === 'ka' ? 'რატომ?' : 'Reasons', $xpath->query('.//h3', $article)->item(0)->textContent);
        $this->assertStringContainsString($content['main_scenario']['label'][$locale], $article->textContent);
        $this->assertStringContainsString($content['alternative_scenario']['label'][$locale], $article->textContent);
        $this->assertStringContainsString('badge-level-'.strtolower($level), $document->saveHTML($article));
        $this->assertStringNotContainsString('"main_scenario"', $article->textContent);
    }

    public function test_version_five_installs_exact_admin_instruction_and_retains_thresholds(): void
    {
        $settings = MatchScenarioSetting::current();
        $settings->save();
        $rules = $settings->rules;
        $this->artisan('scenarios:prompt-v5', ['--apply' => true])->assertSuccessful();
        $this->assertSame(MatchScenarioRules::FINAL_SYSTEM_PROMPT, $settings->fresh()->system_prompt);
        $this->assertSame(5, $settings->fresh()->rules['scenario_version']);
        $this->assertSame($rules['minimum_volume'], $settings->fresh()->rules['minimum_volume']);
    }

    public function test_version_five_generation_accepts_direct_picks_and_rejects_empty_alternative(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $decision = app(MatchScenarioRules::class)->evaluate($this->evidence(92, 0, 0), config('match_scenarios.rules') + ['scenario_version' => 5]);
        $content = $this->content(['level' => 'D2', 'main_scenario' => ['market' => '1X2', 'pick' => 'X', 'label' => ['ka' => 'ფრე', 'en' => 'Draw']],
            'alternative_scenario' => ['market' => 'OU_2.5', 'pick' => 'UNDER', 'label' => ['ka' => 'ნაკლები 2.5 გოლი', 'en' => 'Under 2.5 Goals']]]);
        $content['reasons'] = ['en' => ['A draw is the main scenario.', 'A low-scoring game is an alternative.'],
            'ka' => ['მთავარი სცენარია ფრე.', 'ალტერნატივაა დაბალგოლიანი თამაში.']];
        Http::preventStrayRequests();
        $invalid = array_replace($content, ['alternative_scenario' => null]);
        Http::fake(['api.anthropic.com/*' => Http::sequence()
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])
            ->push(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($invalid)]]])]);
        $result = app(MatchScenarioWriter::class)->write($this->evidence(92, 0, 0), $decision, MatchScenarioRules::FINAL_SYSTEM_PROMPT);
        $this->assertSame($content, $result['content']);
        Http::assertSent(fn ($request): bool => str_starts_with($request['system'], MatchScenarioRules::FINAL_SYSTEM_PROMPT)
            && ! str_contains($request['system'], 'Keep null scenarios null')
            && $request['output_config']['format']['schema']['properties']['alternative_scenario']['type'] === 'object');
        $this->expectException(\RuntimeException::class);
        app(MatchScenarioWriter::class)->write($this->evidence(92, 0, 0), $decision, MatchScenarioRules::FINAL_SYSTEM_PROMPT);
    }

    #[TestWith([85, 6, 1, 1.45, 'D1'])]
    #[TestWith([85, 5, 1, 1.45, 'F'])]
    #[TestWith([85, -6, -5, 1.45, 'F'])]
    #[TestWith([59, 2, 3, 2.5, 'E'])]
    #[TestWith([61, -6, -5, 1.8, 'A'])]
    #[TestWith([85, 0, -5, 1.8, 'B'])]
    #[TestWith([70, 1, 2, 1.8, 'C'])]
    #[TestWith([60, -1, -2, 1.8, 'N'])]
    #[TestWith([80, 6, 1, 1.8, 'C'])]
    #[TestWith([61, 0.01, 0, 1.8, 'C'])]
    public function test_rule_priority_and_strict_boundaries(float $share, float $back, float $pin, float $price, string $expected): void
    {
        $data = $this->evidence($share, $back, $pin, $price);
        if ($expected === 'E') {
            $data['markets']['match']['away']['betfair']['pct_change'] = -1;
            $data['markets']['match']['away']['pinnacle']['pct_change'] = -2;
        }
        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));
        $this->assertSame($expected, $decision['level']);
    }

    #[TestWith([91, 0, 0, 1.45, 'D2'])]
    #[TestWith([90, 0, 0, 1.45, 'F'])]
    #[TestWith([91, 0.01, 0, 2, 'D2'])]
    #[TestWith([91, 5.01, 0, 2, 'D2'])]
    #[TestWith([91, 5.01, 0.01, 2, 'D1'])]
    #[TestWith([85, 6, -1, 2, 'E'])]
    #[TestWith([91, 1, -1, 1.45, 'F'])]
    #[TestWith([91, 0, null, 2, 'N'])]
    #[TestWith([91, null, 0, 2, 'N'])]
    #[TestWith([91, -0.01, 0, 2, 'N'])]
    #[TestWith([60, 1, -1, 2, 'E'])]
    public function test_public_trap_priority_strict_share_and_missing_data_boundaries(float $share, ?float $back, ?float $pin, float $price, string $expected): void
    {
        $decision = app(MatchScenarioRules::class)->evaluate($this->evidence($share, $back, $pin, $price), config('match_scenarios.rules'));

        $this->assertSame($expected, $decision['level']);
        $this->assertSame(2, $decision['rule_version']);
    }

    public function test_public_trap_uses_the_volume_leader_and_preserves_pinnacle_only_movement(): void
    {
        $data = $this->evidence(5, 0, 0);
        $data['markets']['match']['away']['betfair']['pct_change'] = 0;
        $data['markets']['match']['away']['pinnacle']['pct_change'] = 2;

        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));

        $this->assertSame('D2', $decision['level']);
        $this->assertSame('away', $decision['main']['selection']);
        $this->assertTrue($decision['metrics']['pinnacle_only_move']);
    }

    #[TestWith([91, 6, 1, 'D1'])]
    #[TestWith([91, 0, 0, 'D2'])]
    #[TestWith([70, 1, -1, 'E'])]
    #[TestWith([70, 1, 1, 'C'])]
    #[TestWith([50, 0, 0, 'N'])]
    public function test_strong_goal_totals_override_suspicious_or_unclear_1x2_levels(float $share, float $back, float $pin, string $level): void
    {
        $data = $this->evidence($share, $back, $pin, 2);
        $data['markets']['2.5']['over'] = ['volume_pct' => 75, 'betfair' => ['pct_change' => -2], 'pinnacle' => ['pct_change' => -1]];
        $data['markets']['btts']['yes'] = ['volume_pct' => 85, 'betfair' => ['pct_change' => -1], 'pinnacle' => ['pct_change' => -3]];

        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));

        $this->assertSame($level, $decision['level']);
        $this->assertSame(['market' => 'btts', 'selection' => 'yes'], $decision['main']);
        $this->assertSame($level === 'N' ? null : ['market' => 'match', 'selection' => 'home'], $decision['alternative']);
    }

    public function test_goal_totals_do_not_override_at_seventy_percent_or_with_missing_confirmation_or_negative_goal_selections(): void
    {
        $data = $this->evidence(91, 0, 0, 2);
        $confirmed = ['volume_pct' => 95, 'betfair' => ['pct_change' => -2], 'pinnacle' => ['pct_change' => -1]];
        $data['markets']['2.5']['under'] = $confirmed;
        $data['markets']['btts']['no'] = $confirmed;
        $data['markets']['2.5']['over'] = array_replace($confirmed, ['volume_pct' => 70]);
        $data['markets']['btts']['yes'] = array_replace($confirmed, ['pinnacle' => ['pct_change' => null]]);

        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));

        $this->assertSame(['market' => 'match', 'selection' => 'home'], $decision['main']);
        $this->assertNull($decision['alternative']);
    }

    public function test_legacy_saved_settings_are_upgraded_for_future_runs_without_rewriting_existing_analyses(): void
    {
        $rules = config('match_scenarios.rules');
        $rules['priority'] = ['D', 'F', 'E', 'A', 'B', 'C', 'N'];
        $rules['levels']['D'] = $rules['levels']['D1'];
        unset($rules['levels']['D1'], $rules['levels']['D2'], $rules['version']);
        $rules['minimum_volume'] = 12000;
        $settings = MatchScenarioSetting::query()->create(['name' => 'default', 'system_prompt' => 'Existing instruction.', 'rules' => $rules]);
        $old = $this->scenario(['level' => 'D']);

        $effective = MatchScenarioSetting::current();

        $this->assertSame(MatchScenarioRules::PRIORITY, $effective->rules['priority']);
        $this->assertSame(12000, $effective->rules['minimum_volume']);
        $this->assertStringContainsString(MatchScenarioRules::PROMPT, $effective->system_prompt);
        $this->assertSame('D', $old->fresh()->level);
        $this->assertSame($rules, $settings->fresh()->rules);
    }

    public function test_d2_generation_requires_the_exact_bilingual_risk_warning_and_sends_the_revised_rules(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $data = $this->evidence(91, 0, 0, 2);
        $decision = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));
        $content = $this->content(['level' => 'D2', 'risk' => MatchScenarioRules::PUBLIC_TRAP_RISK]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);

        $result = app(MatchScenarioWriter::class)->write($data, $decision, 'Explain market data.');

        $this->assertSame(MatchScenarioRules::PUBLIC_TRAP_RISK, $result['content']['risk']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $input = json_decode($request['messages'][0]['content'], true);

            return str_contains($request['system'], MatchScenarioRules::PROMPT)
                && $input['public_trap_warning'] === MatchScenarioRules::PUBLIC_TRAP_RISK
                && $request['output_config']['format']['schema']['properties']['risk']['properties']['en']['enum'] === [MatchScenarioRules::PUBLIC_TRAP_RISK['en']];
        });
    }

    public function test_level_column_rollback_refuses_to_truncate_public_trap_archives(): void
    {
        $this->scenario(['level' => 'D2']);
        $migration = require database_path('migrations/2026_12_12_225742_widen_match_scenario_level_for_danger_subtypes.php');
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Cannot narrow the level column');

        $migration->down();
    }

    public function test_d2_response_cannot_omit_the_public_trap_warning(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->content(['level' => 'D2']))]]])]);
        $this->expectException(\RuntimeException::class);

        app(MatchScenarioWriter::class)->write($this->evidence(91, 0, 0), ['level' => 'D2', 'main' => ['market' => 'match', 'selection' => 'home']], 'Explain facts.');
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_system_info_has_the_exact_localized_general_text_and_d2_cards_render(string $locale): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $this->scenario(['level' => 'D2']);
        $expected = $locale === 'ka'
            ? 'ეს არის ჩვენი შიდა ანალიტიკური სისტემა, რომელიც აფასებს ბაზრის ვოლუმისა და კოეფიციენტების დინამიკას. A დონე ნიშნავს ყველაზე სუფთა და საიმედო სიგნალს, ხოლო D დონე — ყველაზე სარისკოს. ჩვენ არ ვაკეთებთ გარანტირებულ პროგნოზებს, არამედ ვაჩვენებთ ბაზრის ლოგიკურ სცენარებს.'
            : 'This is our internal analytical system that evaluates market volume and odds dynamics. Level A means the cleanest and most reliable signal, while Level D means the riskiest. We do not make guaranteed predictions, but rather show you the logical market scenarios.';

        $response = $this->get(route('scenarios.'.$locale));

        $response->assertSee($expected)->assertSee('badge-level-d2', false);
        $document = new \DOMDocument;
        $document->loadHTML($response->getContent(), LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertSame($expected, trim($xpath->query('//details[@id="scenarioSystemInfo"]//p')->item(0)->textContent));
        $this->assertSame('?', trim($xpath->query('//details[@id="scenarioSystemInfo"]/summary')->item(0)->textContent));
    }

    public function test_missing_pinnacle_history_cannot_fabricate_confirmation_or_a_danger_signal(): void
    {
        $result = app(MatchScenarioRules::class)->evaluate($this->evidence(85, 8, null), config('match_scenarios.rules'));
        $this->assertSame('N', $result['level']);
        $this->assertNull($result['main']);
    }

    public function test_strong_totals_replace_an_unclear_main_view_without_changing_the_1x2_level(): void
    {
        $data = $this->evidence(70, 2, -1);
        $data['markets']['2.5']['over'] = ['volume_pct' => 75, 'betfair' => ['pct_change' => -5], 'pinnacle' => ['pct_change' => -3]];
        $result = app(MatchScenarioRules::class)->evaluate($data, config('match_scenarios.rules'));
        $this->assertSame('E', $result['level']);
        $this->assertSame(['market' => '2.5', 'selection' => 'over'], $result['main']);
        $this->assertSame(['market' => 'match', 'selection' => 'home'], $result['alternative']);
    }

    #[TestWith(['2. Bundesliga', 'Germany', 1500])]
    #[TestWith(['German Bundesliga 2', '', 1500])]
    #[TestWith(['Bundesliga', 'Germany', 10000])]
    #[TestWith(['2. Bundesliga Women', 'Germany', 10000])]
    #[TestWith(['2. Bundesliga', 'Austria', 10000])]
    public function test_volume_exception_only_matches_the_german_second_division(string $league, string $country, int $expected): void
    {
        $this->assertSame((float) $expected, app(MatchScenarioRules::class)->minimumVolume($league, $country, config('match_scenarios.rules')));
    }

    public function test_history_preserves_each_observation_and_uses_the_original_valid_baseline(): void
    {
        $history = [['timestamp' => time() - 60, 'odds' => 1.9], ['timestamp' => time() - 120, 'odds' => 2], ['timestamp' => time() + 100, 'odds' => 1.5]];
        $quote = app(MatchScenarioData::class)->odds(2, 1.8, $history);
        $this->assertEqualsWithDelta(-10, $quote['pct_change'], .0001);
        $this->assertSame([2.0, 1.9], array_column($quote['movement_history'], 'odds'));
        $this->assertNull(app(MatchScenarioData::class)->odds(null, 1.8, [])['pct_change']);
    }

    private function content(array $overrides = []): array
    {
        return array_replace(['level' => 'A', 'leading_side' => '1',
            'main_scenario' => ['market' => '1X2', 'pick' => '1', 'label' => ['ka' => 'მასპინძლის გამარჯვება (1)', 'en' => 'Home win (1)']],
            'alternative_scenario' => null,
            'reasons' => ['en' => ['Share is 85%.', 'Opening odds were 2.00.', 'Current odds are 1.80.'],
                'ka' => ['წილი არის 85%.', 'საწყისი კოეფიციენტი იყო 2.00.', 'მიმდინარე კოეფიციენტია 1.80.']],
            'risk' => ['en' => 'The market may reverse.', 'ka' => 'ბაზრის მიმართულება შეიძლება შეიცვალოს.'],
            'data_gaps' => [], 'level_changed' => null, 'change_note' => null], $overrides);
    }

    public function test_structured_generation_uses_requested_model_and_preserves_both_languages(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->content())]]])]);
        $result = app(MatchScenarioWriter::class)->write($this->evidence(), ['level' => 'A', 'main' => ['market' => 'match', 'selection' => 'home']], 'Explain the supplied facts.');
        $this->assertSame($this->content(), $result['content']);
        $this->assertSame('anthropic', $result['provider']);
        Http::assertSent(fn ($request): bool => $request['model'] === 'claude-opus-5-5' && $request['output_config']['format']['type'] === 'json_schema'
            && json_decode($request['messages'][0]['content'], true)['computed_decision']['level'] === 'A'
            && str_ends_with($request['system'], MatchScenarioWriter::CARD_WRITING_INSTRUCTIONS));
    }

    #[TestWith(['1', null])]
    #[TestWith(['2', false])]
    #[TestWith(['X', null])]
    #[TestWith([null, null])]
    public function test_anthropic_schema_accepts_string_enum_values_and_nullable_fields_without_union_type_arrays(?string $leader, ?bool $changed): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $positions = $leader === null ? [] : [match ($leader) {
            '1' => 'home', '2' => 'away', 'X' => 'draw'
        } => ['volume_pct' => 91]];
        $content = $this->content(['level' => 'N', 'leading_side' => $leader, 'main_scenario' => null, 'level_changed' => $changed]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);

        $result = app(MatchScenarioWriter::class)->write(['markets' => ['match' => $positions]], ['level' => 'N', 'main' => null], 'Explain facts.', $changed === false ? 'N' : null);

        $this->assertSame($content, $result['content']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $schema = $request['output_config']['format']['schema'];
            $valid = function (array $node) use (&$valid): bool {
                if (isset($node['type']) && ! is_string($node['type'])) {
                    return false;
                }
                foreach ($node['enum'] ?? [] as $value) {
                    if (($node['type'] ?? '') === 'string' && ! is_string($value)) {
                        return false;
                    }
                }
                foreach (array_merge(array_values($node['properties'] ?? []), $node['anyOf'] ?? [], isset($node['items']) ? [$node['items']] : []) as $child) {
                    if (! $valid($child)) {
                        return false;
                    }
                }

                return true;
            };

            return $valid($schema);
        });
    }

    public function test_temporary_outage_uses_gpt6_sol_fallback_with_no_response_storage(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key', 'match_scenarios.openai_key' => 'fallback-key']);
        Http::fake(['api.anthropic.com/*' => Http::response([], 503), 'api.openai.com/*' => Http::response(['status' => 'completed', 'output' => [['content' => [['type' => 'output_text', 'text' => json_encode($this->content(['level' => 'N', 'leading_side' => null, 'main_scenario' => null]))]]]]])]);
        $result = app(MatchScenarioWriter::class)->write([], ['level' => 'N'], 'Explain only the supplied data.');
        $this->assertSame('openai', $result['provider']);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.openai.com/v1/responses' && $request['model'] === 'gpt-6-sol' && $request['store'] === false);
    }

    #[TestWith(['missing_ka'])]
    #[TestWith(['forbidden'])]
    #[TestWith(['truncated'])]
    public function test_invalid_or_truncated_content_is_never_published(string $case): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $content = $this->content();
        if ($case === 'missing_ka') {
            unset($content['reasons']['ka']);
        }
        if ($case === 'forbidden') {
            $content['risk']['en'] = 'AI predictions are guaranteed.';
        }
        Http::fake(['*' => Http::response(['stop_reason' => $case === 'truncated' ? 'max_tokens' : 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);
        $this->expectException(\RuntimeException::class);
        app(MatchScenarioWriter::class)->write([], ['level' => 'N'], 'Explain facts.');
    }

    public function test_one_request_carries_both_languages_and_overrides_a_previously_saved_prompt_format(): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->content())]]])]);

        $result = app(MatchScenarioWriter::class)->write($this->evidence(), ['level' => 'A', 'main' => ['market' => 'match', 'selection' => 'home']], 'Old saved prompt: explain the supplied facts.');

        $this->assertSame('მასპინძლის გამარჯვება (1)', $result['content']['main_scenario']['label']['ka']);
        Http::assertSentCount(1);
        Http::assertSent(function ($request): bool {
            $input = json_decode($request['messages'][0]['content'], true);
            $properties = $request['output_config']['format']['schema']['properties'];

            return $input['languages'] === ['ka', 'en'] && $input['output_contract']['leading_side'] === '1'
                && $input['output_contract']['main_scenario'] === ['market' => '1X2', 'pick' => '1']
                && str_contains($request['system'], 'Old saved prompt')
                && str_contains($request['system'], MatchScenarioWriter::HYBRID_INSTRUCTIONS)
                && $properties['risk']['required'] === ['ka', 'en'] && isset($properties['change_note']);
        });
    }

    #[TestWith(['missing_label'])]
    #[TestWith(['english_in_georgian'])]
    #[TestWith(['changed_level'])]
    #[TestWith(['changed_pick'])]
    #[TestWith(['missing_gap'])]
    #[TestWith(['unexpected_note'])]
    public function test_incomplete_localization_or_changes_to_computed_facts_are_rejected(string $case): void
    {
        config(['match_scenarios.anthropic_key' => 'test-key']);
        $content = $this->content(['data_gaps' => ['OU_0.5']]);
        if ($case === 'missing_label') {
            unset($content['main_scenario']['label']['ka']);
        } elseif ($case === 'english_in_georgian') {
            $content['risk']['ka'] = $content['risk']['en'];
        } elseif ($case === 'changed_level') {
            $content['level'] = 'D';
        } elseif ($case === 'changed_pick') {
            $content['main_scenario']['pick'] = '2';
        } elseif ($case === 'missing_gap') {
            $content['data_gaps'] = [];
        } else {
            $content['change_note'] = ['en' => 'The level changed.', 'ka' => 'დონე შეიცვალა.'];
        }
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);
        $this->expectException(\RuntimeException::class);

        app(MatchScenarioWriter::class)->write($this->evidence() + ['data_gaps' => ['OU_0.5']], ['level' => 'A', 'main' => ['market' => 'match', 'selection' => 'home']], 'Explain only these facts.');
    }

    public function test_final_cycle_generates_bilingual_change_note_against_the_saved_preliminary_level(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        $this->scenario(['level' => 'C', 'kickoff_at' => now()->addMinutes(15)]);
        $final = $this->scenario(['status' => 'pending', 'stage' => 'final', 'kickoff_at' => now()->addMinutes(15), 'publish_at' => now()->addMinutes(10)]);
        $content = $this->content(['level_changed' => true, 'change_note' => ['ka' => 'დონე შეიცვალა C-დან A-მდე.', 'en' => 'The level changed from C to A.']]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);

        (new GenerateMatchScenario($final->id))->handle(app(MatchScenarioWriter::class));

        $this->assertSame($content, $final->fresh()->content);
        $this->assertSame('ready', $final->fresh()->status);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => json_decode($request['messages'][0]['content'], true)['previous_level'] === 'C');
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_cards_render_only_the_selected_language_and_escape_generated_labels(string $locale): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $content = $this->content(['main_scenario' => ['market' => '1X2', 'pick' => '1',
            'label' => ['ka' => 'ქართული <script>alert(7)</script>', 'en' => 'English <script>alert(8)</script>']],
            'change_note' => ['ka' => 'ქართული ცვლილება', 'en' => 'English change note']]);
        $this->scenario(['content' => $content]);

        $response = $this->get(route('scenarios.'.$locale));

        $response->assertSee($content['main_scenario']['label'][$locale])->assertSee($content['reasons'][$locale][0])
            ->assertSee($content['risk'][$locale])->assertSee($content['change_note'][$locale])->assertDontSee('<script>alert(', false);
        $other = $locale === 'ka' ? 'en' : 'ka';
        $response->assertDontSee($content['risk'][$other])->assertDontSee($content['change_note'][$other]);
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_existing_saved_locale_first_analyses_remain_readable(string $locale): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $content = $this->content();
        $legacy = ['en' => ['reasons' => $content['reasons']['en'], 'risk' => $content['risk']['en']],
            'ka' => ['reasons' => $content['reasons']['ka'], 'risk' => $content['risk']['ka']]];
        $this->scenario(['content' => $legacy]);

        $this->get(route('scenarios.'.$locale))->assertSee($legacy[$locale]['reasons'][0])->assertSee($legacy[$locale]['risk'])->assertSee('1X2 · 1');
    }

    public function test_safe_status_check_does_not_call_the_provider_or_print_credentials(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'private-test-key-not-for-output']);
        Http::preventStrayRequests();

        $this->artisan('scenarios:check')->expectsOutputToContain('"model":"claude-opus-5-5","provider_configured":true')->doesntExpectOutputToContain('private-test-key-not-for-output')->assertSuccessful();

        Http::assertNothingSent();
    }

    public function test_explicit_provider_self_test_uses_one_hybrid_call_without_saving_an_analysis(): void
    {
        config(['match_scenarios.anthropic_key' => 'private-test-key-not-for-output']);
        $content = $this->content(['level' => 'N', 'leading_side' => null, 'main_scenario' => null,
            'data_gaps' => ['Self-test only: no real fixture, prices or volume supplied.']]);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($content)]]])]);

        $this->artisan('scenarios:check', ['--api-test' => true])->expectsOutputToContain('"api_test":"passed"')
            ->doesntExpectOutputToContain('private-test-key-not-for-output')->assertSuccessful();

        $this->assertDatabaseCount('match_scenarios', 0);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->hasHeader('x-api-key', 'private-test-key-not-for-output')
            && ! str_contains($request->body(), 'private-test-key-not-for-output'));
    }

    public function test_provider_failure_output_does_not_include_the_response_body_or_key(): void
    {
        config(['match_scenarios.anthropic_key' => 'private-test-key-not-for-output']);
        Http::preventStrayRequests();
        Http::fake(['api.anthropic.com/v1/messages' => Http::response(['error' => 'private-provider-message'], 401)]);

        $this->artisan('scenarios:check', ['--api-test' => true])->expectsOutputToContain('"api_test":"failed"')
            ->doesntExpectOutputToContain('private-test-key-not-for-output')->doesntExpectOutputToContain('private-provider-message')->assertFailed();
    }

    public function test_page_and_polling_never_expose_backend_credentials_or_prompts(): void
    {
        config(['match_scenarios.anthropic_key' => 'private-test-key-not-for-output', 'match_scenarios.openai_key' => 'private-fallback-key-not-for-output']);
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $this->scenario(['settings_snapshot' => ['system_prompt' => 'private-system-prompt-not-for-output']]);

        foreach (['en', 'ka'] as $locale) {
            foreach ([$this->get(route('scenarios.'.$locale)), $this->getJson(route('scenarios.'.$locale))] as $response) {
                $response->assertDontSee('private-test-key-not-for-output')->assertDontSee('private-fallback-key-not-for-output')
                    ->assertDontSee('private-system-prompt-not-for-output');
            }
        }
    }

    private function scenario(array $overrides = []): MatchScenario
    {
        return MatchScenarioFactory::new()->create(array_replace(['sport' => 'football', 'event_id' => '123', 'stage' => 'preliminary', 'status' => 'ready',
            'home' => '<script>alert(1)</script>', 'away' => 'Away', 'league' => 'Cup', 'kickoff_at' => now()->addHour(), 'publish_at' => now()->subMinute(),
            'expires_at' => now()->addDays(5), 'level' => 'A', 'decision' => ['level' => 'A', 'main' => ['market' => 'match', 'selection' => 'home'], 'alternative' => null],
            'content' => $this->content(), 'evidence' => $this->evidence(), 'settings_snapshot' => ['system_prompt' => 'Explain facts.']], $overrides));
    }

    public function test_final_is_hidden_until_five_minutes_before_kickoff_and_replaces_the_preliminary_card(): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $first = $this->scenario();
        $final = $this->scenario(['stage' => 'final', 'publish_at' => $first->kickoff_at->subMinutes(5)]);
        $this->get(route('scenarios.en'))->assertSee('Preliminary View')->assertDontSee('data-scenario-id="'.$final->id.'"', false)->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
        $this->travelTo($first->kickoff_at->subMinutes(5));
        $html = $this->getJson(route('scenarios.en'))->json('html');
        $this->assertStringContainsString('Final Verdict', $html);
        $this->assertStringNotContainsString('Preliminary View', $html);
        $this->assertStringContainsString('data-scenario-id="'.$final->id.'"', $html);
    }

    public function test_archive_starts_at_kickoff_and_expires_at_exactly_five_days(): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDays(7)]), 'customers');
        $scenario = $this->scenario(['kickoff_at' => now(), 'expires_at' => now()->addDays(5)]);
        $this->get(route('scenarios.ka', ['archive' => 1]))->assertSee('მატჩი დაწყებულია');
        $this->get(route('scenarios.en'))->assertDontSee('data-scenario-id="'.$scenario->id.'"', false);
        $this->travelTo($scenario->expires_at);
        $this->get(route('scenarios.en', ['archive' => 1]))->assertDontSee('data-scenario-id="'.$scenario->id.'"', false);
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertDatabaseMissing('match_scenarios', ['id' => $scenario->id]);
    }

    public function test_expired_access_cannot_read_scenario_fragments_and_guests_cannot_edit_rules(): void
    {
        $this->getJson(route('scenarios.en'))->assertForbidden();
        $this->putJson(route('admin.scenarios.update'), ['rules' => '{}'])->assertUnauthorized();
    }

    public function test_generation_is_idempotent_and_never_runs_after_kickoff_or_the_final_deadline(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        Http::fake();
        foreach ([['status' => 'ready'], ['status' => 'pending', 'kickoff_at' => now()->subMinute()], ['status' => 'pending', 'stage' => 'final', 'publish_at' => now()->subSecond()]] as $id => $overrides) {
            $scenario = $this->scenario(['event_id' => (string) $id] + $overrides);
            (new GenerateMatchScenario($scenario->id))->handle(app(MatchScenarioWriter::class));
        }
        Http::assertNothingSent();
    }

    public function test_final_generation_saves_both_languages_once_and_keeps_the_computed_decision(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        Http::fake(['*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => json_encode($this->content())]]])]);
        $scenario = $this->scenario(['status' => 'pending', 'stage' => 'final', 'kickoff_at' => now()->addMinutes(15), 'publish_at' => now()->addMinutes(10)]);
        $job = new GenerateMatchScenario($scenario->id);
        $job->handle(app(MatchScenarioWriter::class));
        $job->handle(app(MatchScenarioWriter::class));
        Http::assertSentCount(1);
        $this->assertSame('ready', $scenario->fresh()->status);
        $this->assertSame('A', $scenario->fresh()->level);
        $this->assertSame($this->content(), $scenario->fresh()->content);
    }

    public function test_disabled_provider_never_creates_or_sends_analyses(): void
    {
        Http::preventStrayRequests();
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('match_scenarios', 0);
    }

    public function test_dispatch_windows_volume_gate_and_two_stages_are_idempotent(): void
    {
        config(['match_scenarios.enabled' => true, 'match_scenarios.anthropic_key' => 'test-key']);
        Bus::fake();
        foreach (['due' => 60, 'early' => 63, 'late' => 57, 'final' => 14, 'small' => 60] as $id => $minutes) {
            DB::table('football_matches')->insert(['unique_key' => $id, 'betfair_match_id' => $id, 'team1' => 'Home', 'team2' => 'Away',
                'tournament' => 'Cup', 'result_status' => 'Prematch', 'start_timestamp' => now()->addMinutes($minutes)->timestamp, 'payload' => '{}']);
        }
        $engineData = $this->evidence();
        $this->partialMock(MatchScenarioData::class, function ($mock) use ($engineData): void {
            $mock->shouldReceive('build')->andReturnUsing(static fn ($sport, $fixture): array => $engineData + [
                'league' => 'Cup', 'country' => 'England', 'matched_total' => $fixture->unique_key === 'small' ? 9999 : 10000]);
        });
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertDatabaseCount('match_scenarios', 2);
        $this->assertDatabaseHas('match_scenarios', ['event_id' => 'due', 'stage' => 'preliminary']);
        $this->assertDatabaseHas('match_scenarios', ['event_id' => 'final', 'stage' => 'final']);
        $final = MatchScenario::query()->where('event_id', 'final')->firstOrFail();
        $this->assertSame($final->kickoff_at->subMinutes(5)->timestamp, $final->publish_at->timestamp);
        $this->assertSame($final->kickoff_at->addDays(5)->timestamp, $final->expires_at->timestamp);
        $this->assertNotNull($final->settings_snapshot['rules']);
        DB::table('football_matches')->where('unique_key', 'due')->update(['start_timestamp' => now()->addMinutes(14)->timestamp]);
        $this->artisan('scenarios:dispatch')->assertSuccessful();
        $this->assertSame(2, MatchScenario::query()->where('event_id', 'due')->count());
        Bus::assertDispatched(GenerateMatchScenario::class);
    }

    public function test_admin_can_save_valid_rules_and_prompt_but_unsafe_rules_are_rejected(): void
    {
        $this->actingAs(UserFactory::new()->create(), 'web');
        $prompt = str_repeat('Explain only the observed market data. ', 3);
        $rules = config('match_scenarios.rules');
        $rules['minimum_volume'] = 12000;
        $this->put(route('admin.scenarios.update'), ['system_prompt' => $prompt, 'rules' => json_encode($rules)])->assertSessionHasNoErrors()->assertRedirect();
        $this->assertSame(12000, MatchScenarioSetting::current()->rules['minimum_volume']);
        $this->assertSame(trim($prompt), MatchScenarioSetting::current()->system_prompt);
        $rules['levels']['D1']['all'][0][0] = 'exec';
        $this->putJson(route('admin.scenarios.update'), ['system_prompt' => $prompt, 'rules' => json_encode($rules)])->assertUnprocessable()->assertJsonValidationErrors('rules');
        $this->assertSame('share', MatchScenarioSetting::current()->rules['levels']['D1']['all'][0][0]);
    }

    #[TestWith([0])]
    #[TestWith([1])]
    #[TestWith([2])]
    public function test_real_database_market_payload_preserves_matched_volume_and_marks_missing_pinnacle_history(int $partialPayload): void
    {
        config(['services.football_match_cache' => false]);
        $key = 'source-match';
        $kickoff = now()->addHour()->timestamp;
        DB::table('football_matches')->insert(['unique_key' => $key, 'betfair_match_id' => '123', 'team1' => 'Home', 'team2' => 'Away',
            'tournament' => 'Cup', 'result_status' => 'Prematch', 'start_timestamp' => $kickoff, 'payload' => json_encode($partialPayload === 2 ? ['markets' => ['win' => [
                ['marketId' => 'win', 'marketType' => 'MATCH_ODDS', 'runnerId' => 'Home', 'runner' => 'Home', 'matched' => 7000, 'market_status' => 'CLOSED'],
            ]]] : ($partialPayload === 1 ? ['markets' => ['totals' => [
                ['marketId' => 'totals', 'marketType' => 'OVER_UNDER_25', 'runnerId' => 'over', 'runner' => 'Over 2.5', 'matched' => 50],
                ['marketId' => 'totals', 'marketType' => 'OVER_UNDER_25', 'runnerId' => 'under', 'runner' => 'Under 2.5', 'matched' => 50],
            ]]] : []))]);
        foreach (['Home' => 7000, 'The Draw' => 2000, 'Away' => 1000] as $name => $amount) {
            $runner = ['marketId' => 'win', 'marketType' => 'MATCH_ODDS', 'runnerId' => $name, 'runner' => $name,
                'backOdds' => 1.8, 'layOdds' => 1.82, 'matched' => $amount, 'liquidity_updated_at' => microtime(true),
                'monitor_matched_baseline' => ['version' => 1, 'odds' => 2.0, 'matched' => 1, 'observed_at' => time() - 100],
                'backOddsHistory' => [['timestamp' => time() - 100, 'odds' => 2.0], ['timestamp' => time() - 1, 'odds' => 1.8]]];
            DB::table('football_markets')->insert(['selection_key' => hash('sha256', $name), 'football_match_unique_key' => $key,
                'market_id' => 'win', 'market_type' => 'MATCH_ODDS', 'runner_id' => $name, 'runner' => $name, 'payload' => json_encode($runner)]);
        }
        $fixture = DB::table('football_matches')->where('unique_key', $key)->first();
        $data = app(MatchScenarioData::class)->build('football', $fixture);
        if ($partialPayload === 2) {
            $this->assertNull($data['matched_total']);
            $this->assertArrayNotHasKey('match', $data['markets']);

            return;
        }
        $this->assertSame(10000.0, $data['matched_total']);
        $this->assertSame(70.0, $data['markets']['match']['home']['volume_pct']);
        $this->assertSame(7000.0, $data['markets']['match']['home']['volume_amount']);
        $this->assertNull($data['markets']['match']['home']['pinnacle']['pct_change']);
        $this->assertNotEmpty($data['data_gaps']);
        $this->assertCount(2, $data['markets']['match']['home']['betfair']['movement_history']);
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_localized_pages_have_working_archive_and_language_links_and_no_sample_cards(string $locale): void
    {
        $this->withoutMiddleware(CustomerAuthService::class);
        $this->withoutVite();
        $this->actingAs(CustomerFactory::new()->create(['trial_ends_at' => now()->addDay()]), 'customers');
        $response = $this->get(route('scenarios.'.$locale));
        $html = $response->getContent();
        $document = new \DOMDocument;
        $document->loadHTML($html, LIBXML_NOERROR | LIBXML_NOWARNING);
        $xpath = new \DOMXPath($document);
        $this->assertSame(route('scenarios.'.$locale, ['archive' => 1]), $xpath->query('//*[@id="btnArchiveToggle"]')->item(0)->getAttribute('href'));
        $this->assertSame(route('scenarios.en'), $xpath->query('//link[@hreflang="en"]')->item(0)->getAttribute('href'));
        $this->assertSame(route('scenarios.ka'), $xpath->query('//link[@hreflang="ka"]')->item(0)->getAttribute('href'));
        $this->assertSame('WebPage', json_decode($xpath->query('//script[@type="application/ld+json"]')->item(0)->textContent, true)['@type']);
        $this->assertStringNotContainsString('FC Magdeburg', $html);
        $this->assertStringNotContainsString('Arsenal', $html);
        $this->assertStringNotContainsString('{{', $html);
        $this->assertStringNotContainsString('Predictions', $html);
    }
}
