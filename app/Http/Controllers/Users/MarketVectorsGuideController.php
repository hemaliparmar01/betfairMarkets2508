<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\View\View;

class MarketVectorsGuideController extends Controller
{
    private const ANALYSIS_DATES = ['2026-12-10'];

    public function index(string $locale): View
    {
        abort_unless(in_array($locale, ['en', 'ka'], true), 404);
        app()->setLocale($locale);
        $dates = array_map(static fn (string $date): array => [
            'date' => $date,
            'label' => CarbonImmutable::parse($date)->locale($locale)->translatedFormat('j F Y'),
            'view' => 'users.guides.market-vectors.analyses.'.$date.'-'.$locale,
        ], array_reverse(self::ANALYSIS_DATES));

        return view('users.guides.market-vectors.'.$locale, [
            'locale' => $locale, 'analyses' => $dates,
            'canonical' => route('market-vectors-guide', ['locale' => $locale]),
            'latestDate' => $dates[0]['date'],
        ]);
    }
}
