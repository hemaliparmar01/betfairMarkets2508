<?php

namespace Tests\Feature;

use Database\Factories\CustomerFactory;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class OddsMonitorSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    private function signIn(): void
    {
        $customer = CustomerFactory::new()->create(['active_session_id' => session()->getId(), 'admin_free_days' => -1]);
        $this->actingAs($customer, 'customers')->withCookie(config('session.cookie'), session()->getId())->withCredentials();
    }

    #[TestWith(['en', 'Betfair Odds & Pinnacle Drops Monitor', 'en_US'])]
    #[TestWith(['ka', 'ბეთფეირის კუშები და პინაკლეს ვარდნები', 'ka_GE'])]
    public function test_private_monitor_renders_localized_seo_social_schema_and_one_gtm_container(string $locale, string $heading, string $socialLocale): void
    {
        $this->signIn();
        $response = $this->withSession(['locale' => $locale])->get('/football/betfair-odds?utm_source=test')
            ->assertOk()->assertViewIs('users.sports.football.odds-monitor')->assertSee('lang="'.$locale.'"', false);
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$response->getContent());
        $xpath = new DOMXPath($document);
        $this->assertSame($heading.' | BF Markets', $xpath->evaluate('string(//title)'));
        $this->assertSame($heading, $xpath->evaluate('string(//h1)'));
        $guide = $xpath->query('//header//div[contains(@class, "monitor-header-actions")]/a')->item(0);
        $this->assertNotNull($guide);
        $this->assertSame(route('market-vectors-guide', ['locale' => $locale]), $guide->getAttribute('href'));
        $this->assertSame($locale === 'ka' ? '📖 ინსტრუქცია' : '📖 User Guide', trim($guide->textContent));
        $this->assertSame('', $guide->getAttribute('target'));
        $this->assertSame(1, $xpath->query('//header//div[contains(@class, "monitor-header-actions")]/button[@data-theme-toggle]')->length);
        $this->assertSame('noindex, follow', $xpath->evaluate('string(//meta[@name="robots"]/@content)'));
        $this->assertSame(route('football.betfair-odds'), $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
        $this->assertSame($socialLocale, $xpath->evaluate('string(//meta[@property="og:locale"]/@content)'));
        $this->assertSame('BF Markets', $xpath->evaluate('string(//meta[@property="og:site_name"]/@content)'));
        $this->assertSame('summary_large_image', $xpath->evaluate('string(//meta[@name="twitter:card"]/@content)'));
        foreach (['description', 'keywords', 'twitter:description'] as $name) {
            $this->assertNotSame('', $xpath->evaluate('string(//meta[@name="'.$name.'"]/@content)'));
        }
        foreach (['//title', '//meta[@name="description"]', '//meta[@property="og:title"]', '//script[@type="application/ld+json"]'] as $selector) {
            $this->assertSame(1, $xpath->query($selector)->length);
        }
        $schema = json_decode($xpath->evaluate('string(//script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('WebApplication', $schema['@type']);
        $this->assertSame(['en', 'ka'], $schema['inLanguage']);
        $this->assertFalse($schema['isAccessibleForFree']);
        $this->assertSame('FinanceApplication', $schema['applicationCategory']);
        $this->assertSame('1200', $xpath->evaluate('string(//meta[@property="og:image:width"]/@content)'));
        $this->assertSame('630', $xpath->evaluate('string(//meta[@property="og:image:height"]/@content)'));
        $this->assertStringNotContainsString('hreflang=', $response->getContent());
        $this->assertSame(1, substr_count($response->getContent(), "'GTM-NHQJ3KC5'"));
        $this->assertStringContainsString("event:'gtm.js'", $response->getContent());
        $response->assertSee('monitor-intro', false)->assertDontSee('data-homepage', false);
        Http::assertNothingSent();
    }

    public function test_language_switch_updates_meta_and_page_copy_on_the_same_canonical_url(): void
    {
        $this->signIn();
        $this->post('/locale', ['locale' => 'ka', 'return_to' => '/football/betfair-odds'])->assertRedirect('/football/betfair-odds');
        $this->get('/football/betfair-odds')->assertOk()->assertSee('lang="ka"', false)->assertSee('ბეთფეირის კუშები და პინაკლეს ვარდნები');
        $this->post('/locale', ['locale' => 'en', 'return_to' => '/football/betfair-odds'])->assertRedirect('/football/betfair-odds');
        $this->get('/football/betfair-odds')->assertOk()->assertSee('lang="en"', false)->assertSee('Betfair Odds &amp; Pinnacle Drops Monitor | BF Markets', false);
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_guest_preview_has_metadata_but_does_not_expose_live_odds_or_allow_snapshot_access(string $locale): void
    {
        $response = $this->withSession(['locale' => $locale])->get('/football/betfair-odds')->assertOk()->assertViewIs('users.fixtures-locked')
            ->assertSee('content="noindex, follow"', false)->assertSee('og:description', false)->assertSee('GTM-NHQJ3KC5')
            ->assertDontSee('data-source=', false);
        $response->assertSee($locale === 'ka' ? 'ბეთფეირის კუშები და პინაკლეს ვარდნები' : 'Betfair Odds & Pinnacle Drops Monitor');
        $this->getJson('/football/betfair-odds/data')->assertForbidden();
    }

    public function test_social_image_is_a_real_1200_by_630_png(): void
    {
        $size = getimagesize(public_path('images/seo/odds-monitor.png'));
        $this->assertSame(1200, $size[0]);
        $this->assertSame(630, $size[1]);
        $this->assertSame('image/png', $size['mime']);
    }
}
