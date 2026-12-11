<?php

namespace Tests\Feature;

use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Vite;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\TestCase;

class MarketVectorsGuideTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Http::preventStrayRequests();
    }

    #[TestWith(['en', 'Reading Market Vectors', 'en_US'])]
    #[TestWith(['ka', 'როგორ ვკითხულობთ', 'ka_GE'])]
    public function test_public_guide_has_localized_metadata_dated_analysis_and_four_working_images(string $locale, string $title, string $ogLocale): void
    {
        $response = $this->withSession(['locale' => $locale === 'en' ? 'ka' : 'en'])
            ->get('/guides/market-vectors/'.$locale)->assertOk();
        $html = $response->getContent();
        $this->assertStringContainsString($title, $html);
        $this->assertStringNotContainsString('example.com', $html);
        $this->assertStringNotContainsString('og-en.jpg', $html);
        $this->assertStringNotContainsString('og-ka.jpg', $html);
        $this->assertStringNotContainsString('id="alert-popup-container"', $html);
        $document = new DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new DOMXPath($document);
        $this->assertSame($locale, $xpath->evaluate('string(//html/@lang)'));
        $this->assertSame($ogLocale, $xpath->evaluate('string(//meta[@property="og:locale"]/@content)'));
        $this->assertSame(asset('favicon.png'), $xpath->evaluate('string(//link[@rel="icon"]/@href)'));
        $this->assertFileExists(public_path('favicon.png'));
        $this->assertStringContainsString('index, follow', $xpath->evaluate('string(//meta[@name="robots"]/@content)'));
        $canonical = route('market-vectors-guide', ['locale' => $locale]);
        $this->assertSame($canonical, $xpath->evaluate('string(//link[@rel="canonical"]/@href)'));
        $this->assertSame($canonical, $xpath->evaluate('string(//meta[@property="og:url"]/@content)'));
        foreach (['en' => 'en', 'ka' => 'ka', 'x-default' => 'en'] as $language => $target) {
            $this->assertSame(route('market-vectors-guide', ['locale' => $target]), $xpath->evaluate('string(//link[@hreflang="'.$language.'"]/@href)'));
        }
        $this->assertSame(1, $xpath->query('//details[@id="analysis-2026-12-10"][@open]')->length);
        $this->assertSame('2026-12-10', $xpath->evaluate('string(//details/summary/time/@datetime)'));
        $this->assertSame(4, $xpath->query('//figure[@data-screenshot]')->length);
        foreach ($xpath->query('//figure[@data-screenshot]') as $figure) {
            $image = $figure->getElementsByTagName('img')->item(0);
            $this->assertSame($figure->getAttribute('data-screenshot'), $image->getAttribute('src'));
            $path = parse_url($image->getAttribute('src'), PHP_URL_PATH);
            $this->assertStringStartsWith('/img/market-vectors/2026-12-10/screen', $path);
            $this->assertFileExists(public_path($path));
            $this->assertNotSame('', $image->getAttribute('alt'));
            [$width, $height] = getimagesize(public_path($path));
            $this->assertSame((string) $width, $image->getAttribute('width'));
            $this->assertSame((string) $height, $image->getAttribute('height'));
        }
        $schema = json_decode($xpath->evaluate('string(//script[@type="application/ld+json"])'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Article', $schema['@type']);
        $this->assertSame('2026-12-10', $schema['datePublished']);
        $this->assertSame($locale, $schema['inLanguage']);
        $this->assertSame($canonical, $schema['mainEntityOfPage']['@id']);
        $this->assertFileExists(public_path(parse_url($schema['image'], PHP_URL_PATH)));
        $this->assertSame(1, substr_count($html, "})(window,document,'script','dataLayer','GTM-NHQJ3KC5')"));
        $this->assertSame(1, substr_count($html, 'ns.html?id=GTM-NHQJ3KC5'));
        Http::assertNothingSent();
    }

    public function test_unknown_locales_and_arbitrary_analysis_paths_are_not_served(): void
    {
        $this->get('/guides/market-vectors/fr')->assertNotFound();
        $this->get('/guides/market-vectors/en/2026-12-10')->assertNotFound();
    }

    #[TestWith(['en'])]
    #[TestWith(['ka'])]
    public function test_public_guide_renders_when_the_vite_manifest_is_unavailable(string $locale): void
    {
        $this->app->forgetInstance(Vite::class);
        $this->app->make(Vite::class)->useBuildDirectory('missing-guide-test-build');

        $this->get('/guides/market-vectors/'.$locale)->assertOk()
            ->assertSee(asset('market-vectors-guide.js'), false);
        $this->assertFileExists(public_path('market-vectors-guide.js'));
    }
}
