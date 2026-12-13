@extends('admin.layouts.main')
@section('title', 'Claude Opus 5.5 — Post-Match Review')
@section('content')
<div class="mx-auto max-w-5xl p-6">
<h1 class="text-2xl font-bold">Claude Opus 5.5</h1>
<p class="my-4">Automated post-match reviews · Daily at 03:00 Asia/Tbilisi. Suggestions require manual review; no rules are changed automatically.</p>
<form method="GET" class="my-4 flex flex-wrap gap-3">
<label>History <select name="days" class="rounded border p-2">@foreach ([7,14,30] as $option)<option value="{{ $option }}" @selected($days === $option)>Last {{ $option }} days</option>@endforeach</select></label>
<label>Status <select name="status" class="rounded border p-2"><option value="">All</option>@foreach (['ready'=>'Completed', 'awaiting_result'=>'Awaiting confirmed result', 'failed'=>'Review failed', 'not_assessable'=>'No assessable main scenario', 'processing'=>'Processing'] as $value=>$label)<option value="{{ $value }}" @selected(request('status') === $value)>{{ $label }}</option>@endforeach</select></label>
<button class="rounded bg-slate-900 px-4 py-2 text-white">Filter</button>
</form>
<p class="my-4">Completed: {{ $counts['ready'] ?? 0 }} · Awaiting results: {{ $counts['awaiting_result'] ?? 0 }} · Failed: {{ $counts['failed'] ?? 0 }}</p>
@forelse ($lessons as $lesson)
@php
    $main = $lesson->analysis_snapshot['decision']['main'] ?? null;
    $fallbackLabel = 'No main scenario';
    if ($main !== null) {
        $fallbackLabel = match ($main['market']) {
            'match' => match ($main['selection']) { 'home' => $lesson->home.' Win (1)', 'away' => $lesson->away.' Win (2)', 'draw' => 'Draw (X)', default => 'Unknown selection' },
            'btts' => 'Both Teams to Score: '.ucfirst($main['selection']),
            default => ucfirst($main['selection']).' '.$main['market'].' Goals',
        };
    }
    $label = $lesson->analysis_snapshot['content']['main_scenario']['label']['en'] ?? $fallbackLabel;
    $score = $lesson->result_snapshot['final_score'] ?? null;
@endphp
<article class="my-4 rounded-xl border p-5" style="overflow-wrap:anywhere">
<h2 class="text-lg font-semibold">{{ $lesson->home }} — {{ $lesson->away }}</h2>
<p>{{ $lesson->league }} · {{ $lesson->kickoff_at->timezone('Asia/Tbilisi')->format('d M Y H:i') }} Asia/Tbilisi</p>
<dl class="mt-3 space-y-2">
<div><dt class="font-semibold">Our Scenario</dt><dd>{{ $lesson->level }} Level · {{ $label }} ({{ ucfirst($lesson->stage) }})</dd></div>
<div><dt class="font-semibold">Actual Result</dt><dd>{{ $score === null ? 'Awaiting a confirmed final score and settlement basis' : $score['home'].' – '.$score['away'] }}@if ($score !== null) · {{ str_replace('_',' ', $lesson->result_snapshot['score_basis']) }}@endif</dd></div>
<div><dt class="font-semibold">Was it correct?</dt><dd>{{ $lesson->was_correct === null ? 'Not assessed' : ($lesson->was_correct ? '✅ Yes' : '❌ No') }}</dd></div>
@if ($lesson->status === 'ready')
<div><dt class="font-semibold">Claude’s Comment</dt><dd>{{ $lesson->content['why'] }}</dd></div>
<div><dt class="font-semibold">Lesson Learned</dt><dd>{{ $lesson->content['lesson_learned'] }}</dd></div>
<div><dt class="font-semibold">Suggested Update — for review only</dt><dd>{{ $lesson->content['suggested_rule_update'] }}</dd></div>
@else
<div><dt class="font-semibold">Review Status</dt><dd>{{ str_replace('_',' ', $lesson->status) }}@if ($lesson->failure_code) · {{ str_replace('_',' ', $lesson->failure_code) }}@endif</dd></div>
@endif
</dl>
</article>
@empty
<p role="status" class="rounded border p-5">No post-match review history for this period yet.</p>
@endforelse
{{ $lessons->links() }}
</div>
@endsection
