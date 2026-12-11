@php $append = $append ?? false; $checkAuthAndSubscription = checkAuthAndSubscription(); @endphp
@if (! $append)<div class="fixtures-container overflow-x-auto [scrollbar-width:thin]">@endif
@forelse ($data as $group)
    <h2 data-league-header="{{ ($group['tournament_country'] ?? '').'|'.$group['tournament_name'].'|'.$group['status'] }}" class="mb-2 mt-5 border-b border-[var(--border-neutral-5-2)] pb-2 text-xs font-bold uppercase tracking-wide text-[var(--text-brand-60)] dark:border-[rgb(var(--border))] dark:text-[rgb(var(--text-soft))]">@if (filled($group['tournament_country'] ?? null)){{ $group['tournament_country'] }} : @endif{{ $group['tournament_name'] }}</h2>
    @foreach ($group['matches'] as $race)
        <!--bf-fixture:{{ $race['_fixture_key'] }}:{{ $race['_fixture_version'] }}-->
        @if ($race['_fixture_reuse'])
            <!--bf-fixture-reuse-->
        @else
        @php
            $choices = array_column($race['win_runners'], 'runner', 'runnerId');
            $prediction = ['match_id' => $race['id'], 'poll' => 'winner', 'choices' => $choices, 'counts' => $race['prediction_counts'], 'vote' => $race['prediction_vote'], 'locked' => $race['status'] === 'Finished' || $race['timestamp'] <= time()];
            $viewRunners = array_slice($race['win_runners'], 0, 3);
            $payload = ['timestamp' => $race['timestamp'], 'version' => $race['_odds_version'] ?? 0, 'title' => $race['team1'].' · '.$race['team2'], 'team1' => $race['team1'], 'team2' => $race['team2'], 'status' => $race['status'], 'minutes' => $race['minutes'], 'runners' => $checkAuthAndSubscription['display_odds'] ? array_map(static fn (array $runner): array => array_intersect_key($runner, array_flip(['marketId','handicap','runner','runnerId','number','initialBackOdds','initialBackOddsTimestamp','opening_odds_source','backOddsHistory','odds_history_incomplete','currentBackOdds','backSize','layOdds','laySize','matched','matched_volume'])), $race['win_runners']) : [], 'indicators' => $checkAuthAndSubscription['display_odds'] ? $race['indicators'] : [], 'locked' => ! $checkAuthAndSubscription['display_odds']];
        @endphp
        <div data-match-id="{{ $race['id'] }}" data-horseracing-match-url="{{ route('horseracing.matches.show', $race['id']) }}" data-horseracing-market="{{ json_encode($payload) }}" data-horseracing-prediction="{{ json_encode($prediction) }}" class="event-row my-2 grid min-w-[880px] grid-cols-[28px_90px_minmax(280px,1fr)_100px_320px] items-center gap-3 rounded-xl border border-[var(--border-neutral-5)] bg-[var(--surface-row)] px-3 py-3 text-[var(--text-brand-70)] hover:bg-[var(--surface-neutral-0-16)] dark:border-[rgb(var(--border))] dark:bg-[rgb(var(--surface))] dark:text-[var(--text-on-primary)]">
            <button type="button" data-action="favorite" data-requires-login="{{ auth('customers')->check() ? 'false' : 'true' }}" data-login-url="{{ route('login') }}" data-sport="horseracing" data-event-key="{{ $race['unique_key'] }}" data-event-id="{{ $race['id'] }}" data-team1="{{ $race['team1'] }}" data-team2="{{ $race['team2'] }}" data-start-timestamp="{{ $race['timestamp'] }}" aria-pressed="{{ $race['is_favorite'] ? 'true' : 'false' }}" @class(['fav-star cursor-pointer text-lg text-[var(--text-brand-15-2)]', '!text-[var(--text-warning)]' => $race['is_favorite']])><i class="fas fa-star"></i></button>
            <span class="whitespace-nowrap text-center text-xs font-semibold text-[rgb(var(--text-muted))]">{{ $race['minutes'] }}</span>
            <button type="button" data-action="open-match" class="text-center text-sm font-bold">{{ $race['team1'] }} · {{ $race['team2'] }} @if ($checkAuthAndSubscription['display_odds'])<small class="block text-xs font-normal" data-race-matched>{{ __('Matched') }}: {{ ($totalMatched = \App\Services\BetfairMatchedVolume::book($race['win_runners'])['total']) === null ? '—' : '£'.number_format($totalMatched, 2) }}</small>@endif <span class="text-[var(--text-amber-500)]" title="{{ $race['favorite_runner']['runner'] ?? '' }}">⭐</span></button>
            <div class="flex justify-center gap-3">
                <button type="button" class="action-icon bg-transparent border-0 [color:var(--text-brand-45)] [font-size:15px] [padding:4px_4px] cursor-pointer [border-radius:8px] [width:28px] text-center [transition:0.2s] disabled:cursor-not-allowed disabled:opacity-30 dark:[color:rgb(var(--primary))] dark:[&:hover]:[background:rgb(var(--surface))] dark:[&:hover]:[color:var(--text-on-primary)] [&:hover]:[background:var(--surface-neutral-5-7)] [&:hover]:[color:rgb(var(--text-main))]"
                    @if ($checkAuthAndSubscription['display_odds'])
                        data-action="market" title="{{ __('Runners and liquidity') }}"
                    @else
                        disabled title="{{ __('Statistics (requires subscription)') }}"
                    @endif
                    ><i class="fas fa-chart-bar" aria-hidden="true"></i></button>
                <button type="button" data-action="chart" title="{{ __('Chart') }}" class="action-icon bg-transparent border-0 [color:var(--text-brand-45)] [font-size:15px] [padding:4px_4px] cursor-pointer [border-radius:8px] [width:28px] text-center [transition:0.2s] disabled:cursor-not-allowed disabled:opacity-30 dark:[color:rgb(var(--primary))] dark:[&:hover]:[background:rgb(var(--surface))] dark:[&:hover]:[color:var(--text-on-primary)] [&:hover]:[background:var(--surface-neutral-5-7)] [&:hover]:[color:rgb(var(--text-main))]"><i class="fas fa-chart-simple" aria-hidden="true"></i></button>
                <button type="button" class="action-icon bg-transparent border-0 [color:var(--text-brand-45)] [font-size:15px] [padding:4px_4px] cursor-pointer [border-radius:8px] [width:28px] text-center [transition:0.2s] disabled:cursor-not-allowed disabled:opacity-30 dark:[color:rgb(var(--primary))] dark:[&:hover]:[background:rgb(var(--surface))] dark:[&:hover]:[color:var(--text-on-primary)] [&:hover]:[background:var(--surface-neutral-5-7)] [&:hover]:[color:rgb(var(--text-main))]"
                    @if ($checkAuthAndSubscription['display_odds'])
                        data-action="prediction" data-requires-login="{{ auth('customers')->check() ? 'false' : 'true' }}" data-login-url="{{ route('login') }}" title="{{ __('Predictions') }}"
                    @else
                        disabled title="{{ __('Prediction (requires subscription)') }}"
                    @endif
                    @disabled($race['status'] !== 'Prematch' || $prediction['locked'])><i class="fas fa-brain" aria-hidden="true"></i></button>
            </div>
            <div data-horse-live-prices class="flex gap-2">
                @foreach (array_pad($viewRunners, 3, []) as $runner)
                    <span @if ($checkAuthAndSubscription['display_odds'] && ($runner['currentBackOdds'] ?? 0) > 0) tabindex="0" data-horseracing-odds-tooltip="{{ ($runner['initialBackOdds'] ?? 0) > 1 ? number_format($runner['initialBackOdds'], 2) : __('Opening pending') }} → {{ number_format($runner['currentBackOdds'], 2) }}" @endif title="{{ $runner['runner'] ?? __('Unavailable') }}" class="inline-flex min-w-[96px] items-center justify-center gap-1 whitespace-nowrap rounded-xl border border-[var(--border-neutral-5-8)] bg-[rgb(var(--surface))] px-2 py-1 text-sm font-bold dark:border-[rgb(var(--border))] dark:bg-[rgb(var(--surface-soft))]">@if ($checkAuthAndSubscription['display_odds']){{ ($runner['currentBackOdds'] ?? 0) > 0 ? number_format($runner['currentBackOdds'], 2) : '—' }}@if (($runner['odds_direction'] ?? '') === 'up')<span class="text-[var(--text-emerald-600)]">↑</span>@elseif (($runner['odds_direction'] ?? '') === 'down')<span class="text-[var(--text-red-500)]">↓</span>@endif @else @include('lock_icon') @endif</span>
                @endforeach
            </div>
        </div>
            @endif
        <!--bf-fixture-end-->
        @endforeach
@empty
    @if (! $append)<p data-horseracing-empty class="py-10 text-center text-sm text-[rgb(var(--text-muted))]">{{ __('No data available.') }}</p>@endif
@endforelse
@if (! $append)
</div>
<div id="horseracingModal" class="fixed inset-0 z-[10000] hidden items-center justify-center overflow-hidden bg-black/60 p-4" role="dialog" aria-modal="true" aria-labelledby="horseracingModalTitle"><div class="max-h-[calc(100dvh-2rem)] w-full max-w-3xl overflow-x-hidden overflow-y-auto overscroll-contain rounded-2xl bg-[rgb(var(--surface))] p-5 text-[var(--text-brand-70)] shadow-xl dark:bg-[rgb(var(--surface))] dark:text-[var(--text-on-primary)]" data-horseracing-modal-panel></div></div>
@endif
