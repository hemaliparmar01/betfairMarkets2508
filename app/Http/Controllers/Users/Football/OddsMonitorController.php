<?php

namespace App\Http\Controllers\Users\Football;

use App\Http\Controllers\Controller;
use App\Services\OddsMonitorMarkets;
use App\Services\OddsMonitorSnapshot;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class OddsMonitorController extends Controller
{
    public function index(): View
    {
        return view('users.sports.football.odds-monitor');
    }

    public function snapshot(Request $request, OddsMonitorSnapshot $monitor): JsonResponse
    {
        $data = $request->validate(['sport' => ['sometimes', Rule::in(array_keys(OddsMonitorMarkets::SPORTS))], 'day' => ['sometimes', Rule::in(['today', 'tomorrow'])], 'sort' => ['sometimes', Rule::in(['league', 'time'])], 'market' => ['sometimes', 'string', 'regex:/^(?:match|btts|first-match|first-0\.5|first-1\.5|(?:[1-9]\d{0,2}|0)(?:\.\d{1,4})?|1000)$/D']]);

        return response()->json($monitor->snapshot($data['day'] ?? 'today', $data['market'] ?? 'match', $data['sort'] ?? 'league', getCurrentUserTimezone(), $data['sport'] ?? 'football'))
            ->header('Cache-Control', 'private, no-store');
    }
}
