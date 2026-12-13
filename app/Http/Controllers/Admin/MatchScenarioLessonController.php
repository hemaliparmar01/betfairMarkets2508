<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\MatchScenarioLesson;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class MatchScenarioLessonController extends Controller
{
    public function index(Request $request): View
    {
        $input = $request->validate(['days' => ['sometimes', 'integer', 'in:7,14,30'],
            'status' => ['sometimes', 'nullable', 'in:ready,awaiting_result,failed,not_assessable,processing'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:10000']]);
        $days = (int) ($input['days'] ?? 14);
        $query = MatchScenarioLesson::query()->where('kickoff_at', '>=', now()->subDays($days));
        $counts = (clone $query)->selectRaw('status, COUNT(*) AS total')->groupBy('status')->pluck('total', 'status')->all();
        if (! empty($input['status'])) {
            $query->where('status', $input['status']);
        }
        $lessons = $query->orderByDesc('kickoff_at')->orderByDesc('id')->paginate(30)->withQueryString();

        return view('admin.scenario-lessons', compact('lessons', 'days', 'counts'));
    }
}
