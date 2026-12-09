<?php

namespace App\Http\Controllers\Users\Football;

use App\Http\Controllers\Controller;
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
        $data = $request->validate(['day' => ['sometimes', Rule::in(['today', 'tomorrow'])], 'sort' => ['sometimes', Rule::in(['league', 'time'])], 'market' => ['sometimes', Rule::in(OddsMonitorSnapshot::MARKETS)]]);

        return response()->json($monitor->snapshot($data['day'] ?? 'today', $data['market'] ?? 'match', $data['sort'] ?? 'league', getCurrentUserTimezone()))
            ->header('Cache-Control', 'private, no-store');
    }
}
