<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class PublicFormProtectionTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        config(['cache.default' => 'array', 'services.turnstile.enabled' => true, 'services.turnstile.site_key' => 'public-test-key',
            'services.turnstile.secret_key' => 'private-test-key', 'services.turnstile.hostnames' => ['example.test'], 'mail.default' => 'array']);
        Cache::flush();
        Http::preventStrayRequests();
    }

    private function contact(array $changes = []): array
    {
        return array_replace(['name' => 'Test Visitor', 'email' => 'visitor@example.test', 'subject' => 'Support question',
            'message' => 'Please help with my account.', 'company_website' => '', 'cf-turnstile-response' => 'single-use-token'], $changes);
    }

    private function verifyResponse(array $changes = []): void
    {
        Http::fake(['challenges.cloudflare.com/turnstile/v0/siteverify' => Http::response(array_replace(['success' => true, 'hostname' => 'example.test', 'action' => 'contact'], $changes))]);
    }

    public function test_missing_captcha_blocks_both_forms_before_email_or_customer_creation(): void
    {
        Mail::fake();
        foreach (['/contact-us', '/register', '/guides/feature-request'] as $path) {
            $this->postJson($path, [])->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        }
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('contact_messages', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_honeypot_blocks_bots_even_before_keys_are_available(): void
    {
        config(['services.turnstile.enabled' => false]);
        Mail::fake();
        foreach (['/contact-us', '/register', '/guides/feature-request'] as $path) {
            $this->postJson($path, $this->contact(['company_website' => 'https://spam.example']))->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        }
        $this->assertDatabaseCount('contact_messages', 0);
        $this->assertDatabaseCount('customers', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_valid_captcha_sends_one_contact_email_and_never_exposes_the_secret(): void
    {
        $notifications = [];
        Event::listen(MessageSending::class, function (MessageSending $event) use (&$notifications): void {
            $notifications[] = $event->message;
        });
        $this->verifyResponse();
        $this->from('/contact-us')->post('/contact-us', $this->contact())->assertRedirect('/contact-us')->assertSessionHasNoErrors();
        $this->assertDatabaseCount('contact_messages', 1);
        $this->assertCount(1, $notifications);
        Http::assertSent(fn ($request): bool => $request['secret'] === 'private-test-key' && $request['response'] === 'single-use-token' && $request['remoteip'] === '127.0.0.1');
        $this->get('/contact-us')->assertOk()->assertSee('data-sitekey="public-test-key"', false)->assertDontSee('private-test-key');
    }

    public function test_wrong_hostname_action_expired_or_duplicate_tokens_are_rejected(): void
    {
        foreach ([['success' => false, 'error-codes' => ['timeout-or-duplicate']], ['hostname' => 'attacker.test'], ['action' => 'register']] as $index => $response) {
            $this->verifyResponse($response);
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($index + 1)])
                ->postJson('/contact-us', $this->contact())->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        }
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public function test_provider_outage_and_missing_secret_fail_closed_when_enabled(): void
    {
        Http::fake(fn () => throw new ConnectionException('Test timeout'));
        $this->postJson('/contact-us', $this->contact())->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        config(['services.turnstile.secret_key' => null]);
        $this->postJson('/contact-us', $this->contact())->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public function test_even_a_repeated_provider_success_cannot_reuse_a_consumed_token(): void
    {
        $this->verifyResponse();
        $this->post('/contact-us', $this->contact())->assertSessionHasNoErrors();
        $this->postJson('/contact-us', $this->contact())->assertUnprocessable()->assertJsonValidationErrors('form_protection');
        $this->assertDatabaseCount('contact_messages', 1);
    }

    public function test_email_limit_applies_even_when_a_bot_changes_ip_address(): void
    {
        config(['services.turnstile.enabled' => false]);
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.'.($attempt + 1)])
                ->postJson('/contact-us', $this->contact(['name' => '']))->assertUnprocessable();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '192.0.2.99'])->postJson('/contact-us', $this->contact())->assertStatus(429);
        $this->assertDatabaseCount('contact_messages', 0);
    }

    public function test_invalid_tokens_are_not_flashed_into_the_session(): void
    {
        $this->verifyResponse(['success' => false]);
        $this->from('/contact-us')->post('/contact-us', $this->contact())->assertRedirect('/contact-us')->assertSessionHasErrors('form_protection')
            ->assertSessionMissing('_old_input.cf-turnstile-response')->assertSessionHasInput('email', 'visitor@example.test');
    }

    public function test_rate_limits_block_repeated_contact_and_registration_attempts_without_provider_calls(): void
    {
        config(['services.turnstile.enabled' => false]);
        Mail::fake();
        for ($attempt = 0; $attempt < 3; $attempt++) {
            $this->postJson('/contact-us', [])->assertUnprocessable();
        }
        $this->postJson('/contact-us', [])->assertStatus(429)->assertHeader('Retry-After');
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/register', [])->assertUnprocessable();
        }
        $this->postJson('/register', [])->assertStatus(429)->assertHeader('Retry-After');
        $this->assertDatabaseCount('customers', 0);
        $this->assertDatabaseCount('contact_messages', 0);
        Http::assertNothingSent();
        Mail::assertNothingSent();
    }

    public function test_successful_registration_captcha_reaches_normal_field_validation(): void
    {
        $this->verifyResponse(['action' => 'register']);
        $this->postJson('/register', ['cf-turnstile-response' => 'register-token'])->assertUnprocessable()->assertJsonValidationErrors('email')->assertJsonMissingValidationErrors('form_protection');
        Http::assertSentCount(1);
    }

    public function test_localized_forms_render_honeypot_and_correct_action_without_secret(): void
    {
        foreach (['en', 'ka'] as $locale) {
            foreach (['/register' => 'register', '/contact-us' => 'contact', '/guides/feature-request' => 'contact'] as $path => $action) {
                $this->withSession(['locale' => $locale])->get($path)->assertOk()->assertSee('name="company_website"', false)
                    ->assertSee('data-action="'.$action.'"', false)->assertSee('challenges.cloudflare.com/turnstile/v0/api.js', false)->assertDontSee('private-test-key');
            }
        }
    }
}
