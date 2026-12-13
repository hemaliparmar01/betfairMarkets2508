<?php

namespace App\Http\Controllers\Users;

use App\Http\Controllers\Controller;
use App\Models\MatchScenario;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class MatchScenarioController extends Controller
{
    public function index(Request $request, string $locale): View|JsonResponse
    {
        app()->setLocale($locale);
        $input = $request->validate(['archive' => ['sometimes', 'boolean'], 'page' => ['sometimes', 'integer', 'min:1', 'max:1000']]);
        $archive = (bool) ($input['archive'] ?? false);
        $eligible = MatchScenario::query()->where('status', 'ready')->where('publish_at', '<=', now())->where('expires_at', '>', now())
            ->where('kickoff_at', $archive ? '<=' : '>', now());
        $latest = (clone $eligible)->selectRaw('MAX(id)')->groupBy('sport', 'event_id');
        $ordered = $eligible->whereIn('id', $latest);
        if (! $archive) {
            $ordered->orderByRaw("CASE WHEN stage = 'final' THEN 0 ELSE 1 END");
        }
        $scenarios = $ordered->orderBy('kickoff_at', $archive ? 'desc' : 'asc')->orderBy('id')->paginate(40)->withQueryString();
        $checkedAt = now()->toIso8601String();
        $heartbeat = Cache::get('MatchScenarios:dispatch', []);
        $monitoringActive = config('match_scenarios.enabled') && ($heartbeat['state'] ?? '') === 'completed'
            && (int) ($heartbeat['at'] ?? 0) >= now()->subMinutes(3)->timestamp;
        $cards = view('users.scenarios.cards', compact('scenarios', 'archive', 'locale', 'checkedAt', 'monitoringActive'));
        if ($request->expectsJson()) {
            return response()->json(['html' => $cards->render(), 'has_more' => $scenarios->hasMorePages()])->header('Cache-Control', 'private, no-store');
        }

        return view('users.scenarios.'.$locale, compact('scenarios', 'archive', 'locale', 'checkedAt', 'monitoringActive'));
    }
}
