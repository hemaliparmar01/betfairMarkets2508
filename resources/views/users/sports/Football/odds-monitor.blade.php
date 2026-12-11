@php
    $ka = app()->isLocale('ka');
    $copy = $ka ? [
        'matched' => 'დადებული თანხა', 'volume' => 'მოცულობა', 'exchangeCurrency' => 'ბირჟის ვალუტა',
        'title' => 'ბეთფეირის კუშები და პინაკლეს ვარდნები',
        'subtitle' => 'ბეთფეირის კოეფიციენტების მონიტორინგი და პინაკლეს ვარდნებთან შედარება',
        'back' => 'უკან', 'theme' => 'მუქი / ნათელი რეჟიმი', 'date' => 'თარიღი:', 'today' => 'დღეს', 'tomorrow' => 'ხვალ',
        'sort' => 'დალაგება:', 'league' => 'ლიგის მიხედვით', 'timeSort' => 'დროის მიხედვით', 'markets' => 'მარკეტები:',
        'sports' => 'სპორტი:', 'firstHalf' => 'პირველი ტაიმი', 'original' => 'პირველი ფასიდან', 'firstReceived' => 'პირველად მიღებული ფასი', 'latestDrop' => 'ბოლო ვარდნა',
        'matchOddsTwoWay' => 'მატჩის შედეგი (1/2)', 'matchOdds' => 'მატჩ ოდსი (1X2)', 'total' => 'მეტი/ნაკლები', 'btts' => 'ორივე გაიტანს (კი/არა)',
        'time' => 'დრო', 'match' => 'მატჩი', 'over' => 'მეტი', 'under' => 'ნაკლები', 'yes' => 'კი', 'no' => 'არა',
        'loading' => 'იტვირთება…', 'live' => 'ცოცხალი განახლებები', 'delayed' => 'განახლებები დაგვიანებულია · ბოლო მიღებული კოეფიციენტები',
        'empty' => 'ამ თარიღისთვის მატჩები არ არის.', 'error' => 'განახლება ვერ მოხერხდა. ხელახლა ვცდილობთ…',
        'access' => 'შესასვლელად საჭიროა აქტიური წვდომა.', 'count' => 'მატჩი', 'lay' => 'LAY',
    ] : [
        'matched' => 'Matched', 'volume' => 'Vol', 'exchangeCurrency' => 'Exchange currency',
        'title' => 'Betfair Odds & Pinnacle Drops Monitor', 'subtitle' => 'Monitor Betfair odds and compare them with Pinnacle drops',
        'back' => 'Back', 'theme' => 'Dark / light mode', 'date' => 'Date:', 'today' => 'Today', 'tomorrow' => 'Tomorrow',
        'sort' => 'Sort by:', 'league' => 'By League', 'timeSort' => 'By Time', 'markets' => 'Markets:',
        'sports' => 'Sports:', 'firstHalf' => 'First Half', 'original' => 'Since first received', 'firstReceived' => 'First received price', 'latestDrop' => 'Latest drop',
        'matchOddsTwoWay' => 'Match Odds (1/2)', 'matchOdds' => 'Match Odds (1X2)', 'total' => 'Over/Under', 'btts' => 'BTTS (Yes/No)',
        'time' => 'Time', 'match' => 'Match', 'over' => 'Over', 'under' => 'Under', 'yes' => 'Yes', 'no' => 'No',
        'loading' => 'Loading…', 'live' => 'Live updates', 'delayed' => 'Updates delayed · last received odds',
        'empty' => 'No matches for this date.', 'error' => 'Unable to update. Retrying…', 'access' => 'Active access is required to continue.', 'count' => 'matches', 'lay' => 'LAY',
    ];
@endphp
<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    @if (\Illuminate\Support\Facades\Route::has('broadcasting.auth.batch'))
<meta name="broadcast-auth-batch-url" content="{{ route('broadcasting.auth.batch', absolute: false) }}">
@endif
    <meta name="color-scheme" content="light dark">
    @include('users.partials.odds-monitor-seo')
    @include('users.partials.google-tag-manager-head')
    <script>try { if (localStorage.getItem('bf-markets-theme') === 'dark') document.documentElement.dataset.theme = 'dark'; } catch (_) {}</script>
    @vite(['resources/users/css/odds-monitor.css', 'resources/users/js/odds-monitor.js'])
</head>
<body>
@include('users.partials.google-tag-manager-body')
<main id="oddsMonitor" class="monitor" data-source="{{ route('football.betfair-odds.data') }}">
    <header class="page-title">
        <a class="back-link" href="{{ route('football.home') }}" data-back>← {{ $copy['back'] }}</a>
        <h1>{{ $seo['heading'] }}</h1>
        <p>{{ $copy['subtitle'] }}</p>
        <div class="live-indicator" role="status" aria-live="polite" data-feed-state>{{ $copy['loading'] }}</div>
        <div class="monitor-header-actions">
            <a class="filter-btn active user-guide-link" href="{{ route('market-vectors-guide', ['locale' => $ka ? 'ka' : 'en']) }}">{{ $ka ? '📖 ინსტრუქცია' : '📖 User Guide' }}</a>
        <button type="button" class="theme-toggle" data-theme-toggle aria-label="{{ $copy['theme'] }}" aria-pressed="false">☾</button>
        </div>
    </header>
    <section class="filter-container" aria-label="{{ $copy['date'] }}">
        <div class="filter-group"><span class="filter-label">{{ $copy['date'] }}</span>
            <button type="button" class="filter-btn active" data-day="today" aria-pressed="true">{{ $copy['today'] }}</button>
            <button type="button" class="filter-btn" data-day="tomorrow" aria-pressed="false">{{ $copy['tomorrow'] }}</button>
            <span class="timezone" data-timezone>{{ getCurrentUserTimezone() }}</span>
        </div>
        <div class="filter-group sort-group"><span class="filter-label">{{ $copy['sort'] }}</span>
            <button type="button" class="filter-btn active" data-sort="league" aria-pressed="true">{{ $copy['league'] }}</button>
            <button type="button" class="filter-btn" data-sort="time" aria-pressed="false">{{ $copy['timeSort'] }}</button>
        </div>
    </section>
    <section class="market-container" aria-label="{{ $copy['sports'] }}"><span class="filter-label">{{ $copy['sports'] }}</span>
        @foreach (['football' => ['Football', 'ფეხბურთი'], 'tennis' => ['Tennis', 'ჩოგბურთი'], 'basketball' => ['Basketball', 'კალათბურთი'], 'cricket' => ['Cricket', 'კრიკეტი'], 'icehockey' => ['Ice Hockey', 'ყინულის ჰოკეი'], 'americanfootball' => ['American Football', 'ამერიკული ფეხბურთი'], 'baseball' => ['Baseball', 'ბეისბოლი']] as $sport => $names)
            <button type="button" class="filter-btn {{ $sport === 'football' ? 'active' : '' }}" data-sport="{{ $sport }}" aria-pressed="{{ $sport === 'football' ? 'true' : 'false' }}">{{ $names[$ka ? 1 : 0] }}</button>
        @endforeach
    </section>
    <section class="market-container" data-markets aria-label="{{ $copy['markets'] }}"><span class="filter-label">{{ $copy['markets'] }}</span>
        <button type="button" class="market-btn active" data-market="match" aria-pressed="true">{{ $copy['matchOdds'] }}</button>
        @foreach (['0.5', '1.5', '2.5', '3.5', '4.5'] as $line)
            <button type="button" class="market-btn" data-market="{{ $line }}" aria-pressed="false">{{ $copy['total'] }} {{ $line }}</button>
        @endforeach
        <button type="button" class="market-btn" data-market="first-match" aria-pressed="false">{{ $copy['firstHalf'] }} · {{ $copy['matchOdds'] }}</button>
        @foreach (['0.5', '1.5'] as $line)
            <button type="button" class="market-btn" data-market="first-{{ $line }}" aria-pressed="false">{{ $copy['firstHalf'] }} · {{ $copy['total'] }} {{ $line }}</button>
        @endforeach
        <button type="button" class="market-btn" data-market="btts" aria-pressed="false">{{ $copy['btts'] }}</button>
    </section>
    <div class="table-wrapper" aria-busy="true" tabindex="0" aria-label="{{ $copy['title'] }}">
        <table class="odds-table"><caption class="sr-only">{{ $copy['title'] }}</caption>
            <thead data-table-head><tr><th scope="col">{{ $copy['time'] }}</th><th scope="col">{{ $copy['match'] }}</th><th scope="col">1</th><th scope="col">X</th><th scope="col">2</th></tr></thead>
            <tbody data-table-body><tr><td colspan="5" class="empty-state loading-state" role="status"><span class="monitor-loader" aria-hidden="true"></span><span class="sr-only">{{ $copy['loading'] }}</span></td></tr></tbody>
        </table>
    </div>
    <p class="monitor-status" data-summary aria-live="polite"></p>
    <section class="monitor-intro">
        <p>{{ $seo['intro'] }}</p>
        <form method="POST" action="{{ route('locale.update') }}" class="monitor-language" aria-label="{{ $ka ? 'ენა' : 'Language' }}">
            @csrf
            <input type="hidden" name="return_to" value="{{ route('football.betfair-odds', absolute: false) }}">
            <button type="submit" name="locale" value="en" class="filter-btn {{ $ka ? '' : 'active' }}" aria-pressed="{{ $ka ? 'false' : 'true' }}">EN</button>
            <button type="submit" name="locale" value="ka" class="filter-btn {{ $ka ? 'active' : '' }}" aria-pressed="{{ $ka ? 'true' : 'false' }}">KA</button>
        </form>
    </section>
</main>
<div class="odds-tooltip" role="tooltip" id="oddsMonitorTooltip" hidden></div>
<script id="oddsMonitorLabels" type="application/json">{!! json_encode($copy, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}</script>
@include('users.partials.platform-alerts')
@include('users.partials.session-access-guard')
</body>
</html>
