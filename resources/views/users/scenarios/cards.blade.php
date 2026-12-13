@php
    $ka = $locale === 'ka';
    $levelNames = $ka ? ['A' => 'სუფთა ვექტორი', 'B' => 'ძლიერი ფავორიტი', 'C' => 'შერეული', 'D' => 'საშიში', 'D1' => 'საშიში', 'D2' => 'ხალხის ხაფანგი', 'D3' => 'ორმაგი ზრდა', 'E' => 'საეჭვო', 'F' => 'Value-რისკი', 'N' => 'გაურკვეველი']
        : ['A' => 'Clean Vector', 'B' => 'Strong Favorite', 'C' => 'Mixed', 'D' => 'Danger', 'D1' => 'Danger / Overload', 'D2' => 'Public Trap', 'D3' => 'Double Drift', 'E' => 'Suspicious', 'F' => 'Value Risk', 'N' => 'Unclear'];
    $selectionLabel = static function (?array $selection) use ($ka): string {
        if ($selection === null) { return '—'; }
        $side = ['home' => '1', 'draw' => 'X', 'away' => '2', 'over' => $ka ? 'მეტი' : 'Over', 'under' => $ka ? 'ნაკლები' : 'Under', 'yes' => $ka ? 'კი' : 'Yes', 'no' => $ka ? 'არა' : 'No'][$selection['selection']] ?? $selection['selection'];
        if ($selection['market'] === 'double_chance') { return $side; }
        return $selection['market'] === 'match' ? '1X2 · '.$side : ($selection['market'] === 'btts' ? 'BTTS · '.$side : $side.' '.$selection['market']);
    };
@endphp
@forelse ($scenarios as $scenario)
<article class="match-card lvl-{{ strtolower($scenario->level) }} {{ $archive ? 'archived' : '' }}" data-scenario-id="{{ $scenario->id }}" data-stage="{{ $scenario->stage }}" data-archived="{{ $archive ? '1' : '0' }}" data-kickoff="{{ $scenario->kickoff_at->timestamp * 1000 }}" data-final="{{ $scenario->stage === 'final' && !$archive ? '1' : '0' }}">
    <div class="card-header">
        <div class="match-info">
            <div class="match-league">{{ ucfirst($scenario->sport) }} · {{ $scenario->league }}</div>
            <h2 class="match-name">{{ $scenario->home }} — {{ $scenario->away }}</h2>
        </div>
        <time class="match-time" datetime="{{ $scenario->kickoff_at->toIso8601String() }}">{{ $scenario->kickoff_at->timezone(getCurrentUserTimezone())->format('d M Y H:i') }} · {{ getCurrentUserTimezone() }}</time>
        <div class="card-status"><span class="badge badge-level-{{ strtolower($scenario->level) }}">{{ $ka ? 'დონე' : 'Level' }} {{ $scenario->level }} · {{ $levelNames[$scenario->level] ?? '' }}</span><span class="badge-new" data-new hidden>✨ NEW!</span></div>
    </div>
    @php
        $content = $scenario->content ?? [];
        $mainLabel = $content['main_scenario']['label'][$locale] ?? $selectionLabel($scenario->decision['main'] ?? null);
        $alternativeLabel = $content['alternative_scenario']['label'][$locale] ?? $selectionLabel($scenario->decision['alternative'] ?? null);
        $reasons = $content['reasons'][$locale] ?? $content[$locale]['reasons'] ?? [];
        $risk = preg_replace('/^\s*⚠\x{FE0F}?\s*/u', '', $content['risk'][$locale] ?? $content[$locale]['risk'] ?? '—');
        $changeNote = $content['change_note'][$locale] ?? null;
    @endphp
    <div class="card-body">
        <div class="scenario-block"><span class="scenario-label">{{ $ka ? 'მთავარი სცენარი' : 'Main Scenario' }}</span><strong class="scenario-value scenario-main-value">{{ $mainLabel }}</strong></div>
        <div class="scenario-block scenario-alternative"><span class="scenario-label">{{ $ka ? 'ალტერნატიული სცენარი' : 'Alternative' }}</span><span class="scenario-value">{{ $alternativeLabel }}</span></div>
    </div>
    <div class="card-footer">
        <h3 class="reasons-heading">{{ $ka ? 'რატომ?' : 'Reasons' }}</h3>
        <ul class="reasons-list">@foreach ($reasons as $reason)<li>{{ $reason }}</li>@endforeach</ul>
        <div class="risk-text">⚠️ {{ $ka ? 'რისკი' : 'Risk' }}: {{ $risk }}</div>
        @if ($changeNote !== null)
        <p class="change-note">{{ $changeNote }}</p>
        @endif
        @if (!empty($scenario->evidence['data_gaps']))
        <p class="data-gap">{{ $ka ? 'ზოგიერთი ბაზრის მონაცემები არასრულია; შესაბამისი სიგნალები შეზღუდულია.' : 'Some market data or histories are incomplete; affected signals are limited.' }}</p>
        @endif
        <p class="status-bar">{{ $archive ? ($ka ? 'მატჩი დაწყებულია — ანალიზი დაარქივებულია.' : 'Match started — view archived.') : ($scenario->stage === 'final' ? ($ka ? '✅ საბოლოო ვერდიქტი — ბაზარი დაფიქსირდა მატჩის დაწყებამდე.' : '✅ Final Verdict — market captured before kick-off.') : ($ka ? '⚠️ წინასწარი ხედვა. საბოლოო განახლება მატჩამდე 5 წუთით ადრე.' : '⚠️ Preliminary View. Final update is scheduled for 5 minutes before kick-off.')) }}</p>
    </div>
</article>
@empty
@if ($archive)
<div class="match-card" role="status" style="padding:24px;white-space:normal">{{ $ka ? 'ბოლო 5 დღის არქივი ცარიელია.' : 'No archived views in the last 5 days.' }}</div>
@else
@include('users.scenarios.monitoring-state')
@endif
@endforelse
@if ($scenarios->hasMorePages())<a class="btn-archive" href="{{ $scenarios->nextPageUrl() }}">{{ $ka ? 'მეტი' : 'More' }}</a>@endif
@if ($scenarios->currentPage() > 1)<a class="btn-archive" href="{{ $scenarios->previousPageUrl() }}">{{ $ka ? 'უკან' : 'Previous' }}</a>@endif
