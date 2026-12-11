<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Services\MatchVolumeRating;
use App\Services\OddsMonitorMarkets;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class MatchVolumeController extends Controller
{
    public function index(string $locale): View
    {
        app()->setLocale($locale);

        return view('users.sports.football.volume-rating-'.$locale);
    }

    public function snapshot(Request $request, MatchVolumeRating $rating): JsonResponse
    {
        $data = $request->validate([
            'sport' => ['sometimes', Rule::in(array_keys(OddsMonitorMarkets::SPORTS))],
            'day' => ['sometimes', Rule::in(['today', 'tomorrow'])],
            'market' => ['sometimes', 'string', 'regex:/^(?:match|btts|first-match|first-0\.5|first-1\.5|(?:[1-9]\d{0,2}|0)(?:\.\d{1,4})?|1000)$/D'],
        ]);

        return response()->json($rating->snapshot($data['day'] ?? 'today', $data['market'] ?? 'match', getCurrentUserTimezone(), $data['sport'] ?? 'football'))
            ->header('Cache-Control', 'private, no-store');
    }
}
