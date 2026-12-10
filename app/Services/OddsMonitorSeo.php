<?php

namespace App\Services;

class OddsMonitorSeo
{
    /** @return array<string, mixed> */
    public function metadata(): array
    {
        $ka = app()->isLocale('ka');
        $heading = $ka ? 'ბეთფეირის კუშები და პინაკლეს ვარდნები' : 'Betfair Odds & Pinnacle Drops Monitor';
        $description = $ka
            ? 'აკონტროლეთ Betfair-ის კოეფიციენტების ცვლილებები და Pinnacle-ის ვარდნები რეალურ დროში — ფეხბურთი, ჩოგბურთი, კალათბურთი და სხვა სპორტები. ფილტრები ლიგის, დროისა და ბაზრების მიხედვით.'
            : 'Track live Betfair odds movements and Pinnacle odds drops across Football, Tennis, Basketball, Cricket, Ice Hockey, American Football & Baseball. Filter by league, time & market.';
        $socialDescription = $ka
            ? 'თვალი ადევნეთ Betfair-ის კოეფიციენტების დინამიკას და Pinnacle-ის ვარდნებს სხვადასხვა სპორტის სახეობასა და ბაზარზე — დღევანდელი და ხვალინდელი მატჩები ნათელ და ბნელ რეჟიმში.'
            : 'Real-time Betfair odds changes and Pinnacle odds drops across 7 sports and multiple markets. Compare fixtures by date, league, and time in light or dark mode.';
        $url = route('football.betfair-odds');
        $image = asset('images/seo/odds-monitor.png');

        return [
            'heading' => $heading, 'title' => $heading.' | BF Markets', 'description' => $description,
            'keywords' => $ka
                ? 'ბეთფეირის კოეფიციენტები, პინაკლეს ვარდნები, კოეფიციენტების ცვლილება, ლაივ კოეფიციენტები, ფეხბურთის კოეფიციენტები, კალათბურთის მეტ ნაკლები, BF Markets'
                : 'Betfair odds monitor, Pinnacle odds drops, odds movement tracker, sharp money odds, Betfair vs Pinnacle odds, live sports odds comparison, football odds drops, basketball over under odds, tennis odds tracker, BF Markets',
            'social_description' => $socialDescription,
            'twitter_description' => $ka ? $socialDescription : 'Track live Betfair odds movements and Pinnacle odds drops across Football, Tennis, Basketball, Cricket, Ice Hockey, American Football & Baseball.',
            'site_name' => 'BF Markets', 'canonical' => $url, 'robots' => 'noindex, follow',
            'image' => $image, 'image_width' => 1200, 'image_height' => 630,
            'intro' => $ka
                ? 'თვალი ადევნეთ Betfair-ის კოეფიციენტების ცვლილებებსა და Pinnacle-ის ვარდნებს რეალურ დროში — ფეხბურთში, ჩოგბურთში, კალათბურთში, კრიკეტში, ყინულის ჰოკეიში, ამერიკულ ფეხბურთსა და ბეისბოლში. შეადარეთ დღევანდელი და ხვალინდელი მატჩები, დაალაგეთ ლიგის ან დროის მიხედვით და შეარჩიეთ მთავარი შედეგის, მეტ/ნაკლებობის, ორივე გაიტანს და პირველი ტაიმის ბაზრები ნათელ ან ბნელ რეჟიმში.'
                : 'Monitor real-time Betfair odds movements alongside Pinnacle odds drops across Football, Tennis, Basketball, Cricket, Ice Hockey, American Football, and Baseball. Compare Today and Tomorrow fixtures, sort by league or start time, and switch across Match Odds, Over/Under, BTTS, and first-half markets in light or dark mode.',
            'schema' => ['@context' => 'https://schema.org', '@type' => 'WebApplication',
                'name' => 'BF Markets — Betfair Odds & Pinnacle Drops Monitor', 'alternateName' => 'ბეთფეირის კუშები და პინაკლეს ვარდნები',
                'applicationCategory' => 'FinanceApplication', 'operatingSystem' => 'Web', 'inLanguage' => ['en', 'ka'],
                'description' => 'Real-time monitoring of Betfair odds movements and Pinnacle odds drops across Football, Tennis, Basketball, Cricket, Ice Hockey, American Football, and Baseball.',
                'url' => $url, 'image' => $image, 'isAccessibleForFree' => false,
                'publisher' => ['@type' => 'Organization', 'name' => 'BF Markets']],
        ];
    }
}
