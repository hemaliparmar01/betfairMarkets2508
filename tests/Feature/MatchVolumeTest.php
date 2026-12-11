<?php

namespace Tests\Feature;

use App\Services\OddsMonitorSnapshot;
use Database\Factories\CustomerFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MatchVolumeTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function signIn(bool $active = true): void
    {
        $customer = CustomerFactory::new()->create(['active_session_id' => session()->getId(), 'trial_ends_at' => $active ? now()->addDay() : now()->subDay(), 'subscription_ends_at' => null, 'timezone' => 'Asia/Tbilisi']);
        $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), session()->getId())->withCredentials();
    }

    private function match(string $id, ?float $total, ?float $share): array
    {
        return ['id' => $id, 'starts_at' => now()->addHour()->timestamp, 'matched_total' => $total,
            'cells' => ['home' => ['matched_share' => $share, 'matched' => $share === null || $total === null ? null : $total * $share / 100,
                'betfair' => ['current' => 1.85, 'previous' => 1.95], 'pinnacle' => ['current' => 1.8]]]];
    }

    public function test_snapshot_prioritizes_ninety_percent_then_total_and_reorders_after_new_data(): void
    {
        $this->signIn();
        $base = ['date' => '2026-12-11', 'timezone' => 'Asia/Tbilisi', 'sides' => ['home', 'draw', 'away'], 'markets' => ['match'], 'pinnacle_feed' => ['state' => 'live']];
        $this->mock(OddsMonitorSnapshot::class)->shouldReceive('snapshot')->with('today', 'match', 'time', 'Asia/Tbilisi', 'football')->twice()->andReturn(
            $base + ['matches' => [$this->match('large', 5000, 80), $this->match('small', 100, 90), $this->match('unknown', null, null)]],
            $base + ['matches' => [$this->match('large', 5001, 91), $this->match('small', 101, 89), $this->match('unknown', null, null)]]
        );

        $first = $this->getJson('/volume-rating/data')->assertOk()->assertJsonPath('matches.0.id', 'small')->assertJsonPath('matches.1.id', 'large')->assertJsonPath('matches.2.matched_total', null);
        $this->assertArrayNotHasKey('pinnacle', $first->json('matches.0.cells.home'));
        $this->assertArrayNotHasKey('pinnacle_feed', $first->json());
        $this->assertStringContainsString('no-store', $first->headers->get('Cache-Control'));
        $this->getJson('/volume-rating/data')->assertOk()->assertJsonPath('matches.0.id', 'large')->assertJsonPath('matches.1.id', 'small');
        Http::assertNothingSent();
    }

    public function test_guest_and_expired_customer_cannot_fetch_volume_data(): void
    {
        $this->getJson('/volume-rating/data')->assertForbidden()->assertJsonPath('access_required', true);
        $this->signIn(false);
        $this->getJson('/volume-rating/data')->assertForbidden()->assertJsonPath('access_required', true);
    }

    public function test_invalid_sport_day_and_market_are_rejected(): void
    {
        $this->signIn();
        foreach (['sport=horseracing' => 'sport', 'sport=customers' => 'sport', 'day=next-week' => 'day', 'market=invalid' => 'market'] as $query => $field) {
            $this->getJson('/volume-rating/data?'.$query)->assertUnprocessable()->assertJsonValidationErrors($field);
        }
    }

    public function test_both_templates_keep_supplied_metadata_gtm_and_localized_routes_without_mock_matches(): void
    {
        $this->signIn();
        foreach (['en' => '/en/volume-rating', 'ka' => '/volume-rating'] as $locale => $path) {
            $response = $this->get($path)->assertOk()->assertSee('id="matchVolume"', false)->assertSee('lang="'.$locale.'"', false)->assertSee('data-day="today"', false);
            $this->assertStringContainsString('href="'.route('volume-rating.'.$locale).'"', $response->getContent());
            $this->assertStringNotContainsString('matchesData', $response->getContent());
            $this->assertStringNotContainsString('og-volume.jpg', $response->getContent());
            $this->assertSame(1, substr_count($response->getContent(), "})(window,document,'script','dataLayer','GTM-NHQJ3KC5')"));
            $this->assertStringContainsString('"@context": "https://schema.org"', $response->getContent());
        }
    }

    public function test_dashboard_card_order_matches_the_requested_navigation(): void
    {
        $html = view('users.layout.header', ['branding' => ['assets' => [], 'defaults' => ['logo' => asset('logo.png')]]])->render();
        $market = strpos($html, route('football.market-activity'));
        $volume = strpos($html, route('volume-rating.en'));
        $pinnacle = strpos($html, route('football.pinnacle-odds'));
        $betfair = strpos($html, route('football.betfair-odds'));
        $this->assertTrue($market < $volume && $volume < $pinnacle && $pinnacle < $betfair);
        app()->setLocale('ka');
        $this->assertStringContainsString('მატჩების ვოლუმი', view('users.layout.header', ['branding' => ['assets' => [], 'defaults' => ['logo' => asset('logo.png')]]])->render());
    }

    public function test_previous_quote_uses_real_previous_odds_and_rejects_invalid_values(): void
    {
        $quote = new \ReflectionMethod(OddsMonitorSnapshot::class, 'quote');
        $monitor = app(OddsMonitorSnapshot::class);

        $result = $quote->invoke($monitor, ['currentBackOdds' => 1.85, 'previousBackOdds' => 1.95]);

        $this->assertSame(1.85, $result['current']);
        $this->assertSame(1.95, $result['previous']);
        $this->assertNull($quote->invoke($monitor, ['currentBackOdds' => 1.85, 'previousBackOdds' => 0])['previous']);
        $this->assertNull($quote->invoke($monitor, ['currentBackOdds' => null, 'previousBackOdds' => 1.95]));
    }
}
