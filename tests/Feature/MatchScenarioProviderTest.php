<?php

namespace Tests\Feature;

use App\Models\MatchScenarioSetting;
use App\Services\MatchScenarioReviewWriter;
use App\Services\MatchScenarioRules;
use App\Services\MatchScenarioWriter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\TestCase;

class MatchScenarioProviderTest extends TestCase
{
    use RefreshDatabase;

    private function configureDeepSeek(): void
    {
        config(['match_scenarios.provider' => 'deepseek', 'match_scenarios.deepseek_key' => 'private-deepseek-test-key',
            'match_scenarios.anthropic_key' => 'paused-claude-test-key', 'match_scenarios.openai_key' => 'paused-openai-test-key']);
        Http::preventStrayRequests();
    }

    private function content(): array
    {
        return ['level' => 'E', 'main_scenario' => ['market' => '1X2', 'pick' => 'X', 'label' => ['ka' => 'ფრე', 'en' => 'Draw']],
            'alternative_scenario' => ['market' => 'BTTS', 'pick' => 'YES', 'label' => ['ka' => 'ორივე გუნდი გაიტანს - დიახ', 'en' => 'Both Teams to Score - Yes']]];
    }

    private function decision(): array
    {
        return ['level' => 'E', 'rule_version' => 7, 'main' => ['market' => 'match', 'selection' => 'draw'],
            'alternative' => ['market' => 'btts', 'selection' => 'yes']];
    }

    public function test_deepseek_uses_json_mode_without_thinking_and_keeps_the_same_output_contract(): void
    {
        $this->configureDeepSeek();
        $content = $this->content();
        Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($content)]]]])]);
        $prompt = MatchScenarioRules::VERSION_SEVEN_SYSTEM_PROMPT;
        $evidence = ['markets' => [], 'data_gaps' => ['Pinnacle current odds unavailable']];

        $result = app(MatchScenarioWriter::class)->write($evidence, $this->decision(), $prompt);

        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame('ორივე გუნდი გაიტანს - კი', $result['content']['alternative_scenario']['label']['ka']);
        $this->assertSame('Both Teams to Score - Yes', $result['content']['alternative_scenario']['label']['en']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->url() === 'https://api.deepseek.com/chat/completions'
            && $request->hasHeader('Authorization', 'Bearer private-deepseek-test-key')
            && ! $request->hasHeader('x-api-key')
            && $request['model'] === 'deepseek-flash'
            && $request['thinking'] === ['type' => 'disabled']
            && $request['response_format'] === ['type' => 'json_object']
            && str_starts_with($request['messages'][0]['content'], $prompt)
            && str_contains($request['messages'][1]['content'], 'Pinnacle current odds unavailable')
            && str_contains($request['messages'][1]['content'], 'Required JSON response schema:')
            && ! str_contains($request->body(), 'private-deepseek-test-key'));
    }

    #[TestWith(['401', 'provider_http_401'])]
    #[TestWith(['429', 'provider_http_429'])]
    #[TestWith(['500', 'provider_http_500'])]
    #[TestWith(['blank', 'provider_invalid_response'])]
    #[TestWith(['length', 'provider_invalid_response'])]
    #[TestWith(['invalid_json', 'invalid_content'])]
    #[TestWith(['extra_reason', 'invalid_content'])]
    #[TestWith(['changed_pick', 'decision_mismatch'])]
    #[TestWith(['connection', 'provider_unavailable'])]
    public function test_deepseek_failures_never_call_a_paused_provider_or_accept_invalid_output(string $case, string $expected): void
    {
        $this->configureDeepSeek();
        $content = $this->content();
        if ($case === 'extra_reason') {
            $content['reasons'] = ['en' => ['Unexpected reason']];
        } elseif ($case === 'changed_pick') {
            $content['main_scenario']['pick'] = '2';
        }
        $response = ['choices' => [['finish_reason' => $case === 'length' ? 'length' : 'stop',
            'message' => ['content' => match ($case) {
                'blank' => '   ', 'invalid_json' => 'not-json', default => json_encode($content),
            }]]]];
        Http::fake(['api.deepseek.com/*' => $case === 'connection' ? Http::failedConnection()
            : Http::response(ctype_digit($case) ? ['error' => ['message' => 'private-provider-error']] : $response, ctype_digit($case) ? (int) $case : 200)]);

        try {
            app(MatchScenarioWriter::class)->write([], $this->decision(), MatchScenarioRules::VERSION_SEVEN_SYSTEM_PROMPT);
            $this->fail('The invalid provider result must be rejected.');
        } catch (RuntimeException $error) {
            $this->assertSame($expected, $error->getMessage());
        }
        Http::assertNotSent(fn ($request): bool => ! str_starts_with($request->url(), 'https://api.deepseek.com/'));
    }

    public function test_missing_deepseek_key_does_not_reuse_the_claude_key(): void
    {
        $this->configureDeepSeek();
        config(['match_scenarios.deepseek_key' => null]);
        $this->assertFalse(app(MatchScenarioWriter::class)->ready());
        try {
            app(MatchScenarioWriter::class)->request('{}', 'Return JSON.', []);
            $this->fail('A configured key is required.');
        } catch (RuntimeException $error) {
            $this->assertSame('provider_unavailable', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_post_match_reviews_also_use_deepseek_while_claude_is_paused(): void
    {
        $this->configureDeepSeek();
        $content = ['was_correct' => false, 'why' => 'The main scenario did not match the settled score.',
            'lesson_learned' => 'Review this result alongside other matches.', 'suggested_rule_update' => 'No rule change is justified from one result.'];
        Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($content)]]]])]);

        $result = app(MatchScenarioReviewWriter::class)->write(['level' => 'E'], ['was_correct' => false]);

        $this->assertSame('deepseek', $result['provider']);
        $this->assertSame($content, $result['content']);
        Http::assertSentCount(1);
        Http::assertNotSent(fn ($request): bool => ! str_starts_with($request->url(), 'https://api.deepseek.com/'));
    }

    public function test_unknown_provider_fails_closed_without_a_request(): void
    {
        $this->configureDeepSeek();
        config(['match_scenarios.provider' => 'unsupported']);
        $this->assertFalse(app(MatchScenarioWriter::class)->ready());
        try {
            app(MatchScenarioWriter::class)->request('{}', 'Return JSON.', []);
            $this->fail('Unsupported providers must not send a request.');
        } catch (RuntimeException $error) {
            $this->assertSame('provider_unavailable', $error->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_switching_back_to_claude_uses_its_original_transport(): void
    {
        $this->configureDeepSeek();
        config(['match_scenarios.provider' => 'anthropic']);
        Http::fake(['api.anthropic.com/*' => Http::response(['stop_reason' => 'end_turn', 'content' => [['type' => 'text', 'text' => '{}']]])]);

        $result = app(MatchScenarioWriter::class)->request('{}', 'Unchanged system prompt', ['type' => 'object']);

        $this->assertSame('anthropic', $result['provider']);
        Http::assertSentCount(1);
        Http::assertSent(fn ($request): bool => $request->hasHeader('x-api-key', 'paused-claude-test-key')
            && $request['system'][0]['text'] === 'Unchanged system prompt'
            && $request['system'][0]['cache_control']['ttl'] === '1h');
    }

    public function test_deepseek_readiness_test_does_not_publish_or_modify_saved_prompt_and_rules(): void
    {
        $this->configureDeepSeek();
        $settings = MatchScenarioSetting::current();
        $rules = MatchScenarioRules::versionSixRules($settings->rules);
        $rules['scenario_version'] = 7;
        $settings->update(['system_prompt' => MatchScenarioRules::VERSION_SEVEN_SYSTEM_PROMPT, 'rules' => $rules]);
        $content = ['level' => 'N', 'main_scenario' => ['market' => '1X2', 'pick' => 'X', 'label' => ['ka' => 'ფრე', 'en' => 'Draw']],
            'alternative_scenario' => ['market' => 'OU_2.5', 'pick' => 'UNDER', 'label' => ['ka' => 'ნაკლები 2.5 გოლი', 'en' => 'Under 2.5 Goals']]];
        Http::fake(['api.deepseek.com/*' => Http::response(['choices' => [['finish_reason' => 'stop', 'message' => ['content' => json_encode($content)]]]])]);

        $this->artisan('scenarios:check', ['--api-test' => true])->expectsOutputToContain('"api_test":"passed"')
            ->doesntExpectOutputToContain('private-deepseek-test-key')->assertSuccessful();

        $this->assertSame(MatchScenarioRules::VERSION_SEVEN_SYSTEM_PROMPT, $settings->fresh()->system_prompt);
        $this->assertSame($rules, $settings->fresh()->rules);
        $this->assertDatabaseCount('match_scenarios', 0);
        Http::assertSentCount(1);
    }
}
