@extends('admin.layouts.main')
@section('title', 'Match Scenarios Settings')
@section('content')
<div class="mx-auto max-w-5xl p-6">
<h1 class="text-2xl font-bold">Match Scenarios — A–F System</h1>
<p class="my-4">Changes apply to future analyses. Provider keys and activation are managed in server configuration.</p>
@if (session('success'))<p role="status">{{ session('success') }}</p>@endif
@if ($errors->any())<div role="alert">@foreach ($errors->all() as $error)<p>{{ $error }}</p>@endforeach</div>@endif
<form method="POST" action="{{ route('admin.scenarios.update') }}" class="space-y-4">
@csrf @method('PUT')
<label class="block">System instruction<textarea name="system_prompt" rows="10" required class="mt-2 block w-full rounded border p-3">{{ old('system_prompt', $settings->system_prompt) }}</textarea></label>
<label class="block">Rules (JSON)<textarea name="rules" rows="24" required class="mt-2 block w-full rounded border p-3 font-mono">{{ old('rules', json_encode($settings->rules, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)) }}</textarea></label>
<p>Version 6 priority: D1 → D2 → D3 → F → E → A → B → C → N. Divergence is E after D1/D2/D3/F. D2/D3 main scenarios remain Draw or Under 2.5. Strong Over 2.5 or BTTS Yes can replace the main selection for D1/E/C/N. Conditions accept only the predefined metrics and comparison operators.</p>
<button type="submit" class="rounded bg-slate-900 px-5 py-3 text-white">Save settings</button>
</form>
</div>
@endsection
