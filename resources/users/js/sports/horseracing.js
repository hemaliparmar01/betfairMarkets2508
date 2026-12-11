import { matchedAmount, matchedMoney, matchedBook, renderMatchedVolume } from '../matchedVolume.js';
import { preserveLiveLayout } from '../liveLayout.js';
import { horsePressureStatus, renderHorseMarketPressure } from '../horseMarketPressure.js';
import { analyzeHorseChange, horseOddsMovement } from '../horseOddsMovement.js';
import { createHorseOddsBook, mergeHorseRunners, watchHorseOdds, horseOddsSubscriptionAllowed } from '../horseOddsStream.js';
import { fixtureVersions, updateFixtureRows } from '../auth/dom.js';
import { renderOddsHistory, captureOddsHistoryScroll, restoreOddsHistoryScroll } from '../oddsHistory';
import { horseFavouriteRanks, orderHorseFavourites } from '../horseFavouriteOrder.js';
import { watchRacingFeed } from '../racingFeed.js';

let oddsTooltip = null;
const hideOddsTooltip = () => { oddsTooltip?.remove(); oddsTooltip = null; };
const showOddsTooltip = (event) => {
    const target = event.target.closest('[data-horseracing-odds-tooltip]');
    if (!target || target.contains(event.relatedTarget)) return;
    hideOddsTooltip();
    oddsTooltip = document.createElement('div');
    oddsTooltip.setAttribute('role', 'tooltip');
    oddsTooltip.dataset.horseracingTooltip = '';
    oddsTooltip.className = 'pointer-events-none fixed z-[10001] whitespace-nowrap rounded-md bg-[var(--surface-heading)] px-2 py-1 text-[11px] font-normal text-white shadow-sm dark:bg-[rgb(var(--surface))] dark:text-[var(--text-on-primary)]';
    oddsTooltip.textContent = target.dataset.horseracingOddsTooltip;
    document.body.append(oddsTooltip);
    const rect = target.getBoundingClientRect();
    const width = oddsTooltip.offsetWidth;
    oddsTooltip.style.left = `${Math.max(8, Math.min(window.innerWidth - width - 8, rect.left + rect.width / 2 - width / 2))}px`;
    oddsTooltip.style.top = `${rect.top > oddsTooltip.offsetHeight + 8 ? rect.top - oddsTooltip.offsetHeight - 6 : rect.bottom + 6}px`;
};
document.addEventListener('pointerover', showOddsTooltip);
document.addEventListener('focusin', showOddsTooltip);
for (const type of ['pointerout', 'focusout']) {
    document.addEventListener(type, (event) => {
        const target = event.target.closest('[data-horseracing-odds-tooltip]');
        if (target && !target.contains(event.relatedTarget)) hideOddsTooltip();
    });
}
document.addEventListener('scroll', hideOddsTooltip, true);
document.addEventListener('click', hideOddsTooltip);
window.addEventListener('resize', hideOddsTooltip);

const dashboard = document.getElementById('horseracingDashboard');
if (dashboard) {
    const csrf = document.querySelector('meta[name="csrf-token"]')?.content ?? '';
    const filters = document.getElementById('horseracingFilters');
        const markets = dashboard.dataset.sourceKind === 'markets';
    let selectedFilter = filters?.querySelector('.filter-pill.active')?.dataset.filter ?? 'all';
    let loadedPages = 1;
    let loading = false;
    let refreshPending = false;
    let pendingAction = null;
    let readRequest = null;
    let appendPending = false;
    let refreshTimer = null;
    let lastRefreshStartedAt = null;
    let activeModal = null;
    const escape = (value) => String(value ?? '').replace(/[&<>"']/g, (char) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);
    const number = (value) => Number(value) > 0 ? Number(value).toFixed(2) : '—';
    const parse = (value) => { try { return JSON.parse(value ?? '{}'); } catch { return {}; } };
    const loader = () => dashboard.querySelector('[data-horseracing-lazy-loader]');
    const content = () => dashboard.querySelector(markets ? '[data-horseracing-market-rows]' : '.fixtures-container');
    const showError = (message) => {
        let notice = dashboard.querySelector('[data-horseracing-error]');
        if (!notice) { notice = document.createElement('p'); notice.dataset.horseracingError = ''; notice.className = "p-3 text-center text-sm text-[var(--text-red-600)]"; dashboard.prepend(notice); }
        notice.textContent = message;
    };
    const liveBook = createHorseOddsBook(id => !markets && [...dashboard.querySelectorAll('[data-match-id]')].some(row => row.dataset.matchId === id), race => {
        const row = [...dashboard.querySelectorAll('[data-match-id]')].find(item => item.dataset.matchId === race.id);
        if (!row) return;
        const payload = parse(row.dataset.horseracingMarket);
        if (payload.locked || Number(payload.version ?? 0) > race.version) return;
        const runners = race.runners.filter(runner => runner.marketType === 'WIN');
        payload.runners = mergeHorseRunners(payload.runners ?? [], runners, race.sent_at);
        payload.version = race.version;
        payload.status = race.market_status === 'SUSPENDED' ? 'Suspended' : race.status;
        payload.indicators = { ...payload.indicators, ...race.indicators };
        row.dataset.horseracingMarket = JSON.stringify(payload);
        const matched = row.querySelector('[data-race-matched]');
        if (matched) matched.textContent = `${globalThis.bfTranslations?.['Matched'] ?? 'Matched'}: ${matchedMoney(matchedBook(payload.runners))}`;
        const favorite = payload.runners.find(runner => String(runner.runnerId) === String(payload.indicators?.favorite_id));
        const favoriteBadge = row.querySelector('[data-action="open-match"] span');
        if (favoriteBadge) favoriteBadge.title = favorite?.runner ?? '';
        const prices = row.querySelector('[data-horse-live-prices]');
        const sorted = [...payload.runners].sort((a, b) => (a.sortPriority ?? 0) - (b.sortPriority ?? 0));
        if (prices) [...prices.children].forEach((cell, index) => {
            const runner = sorted[index];
            const value = runner && Number(runner.currentBackOdds) > 0 && race.market_status !== 'SUSPENDED' && race.status !== 'Finished' ? Number(runner.currentBackOdds).toFixed(2) : '—';
            const changed = cell.dataset.livePrice !== value;
            cell.replaceChildren(document.createTextNode(value));
            if (value !== '—' && ['up', 'down'].includes(runner?.odds_direction)) {
                const arrow = document.createElement('span');
                arrow.textContent = runner.odds_direction === 'up' ? '↑' : '↓';
                arrow.className = runner.odds_direction === 'up' ? 'text-[var(--text-emerald-600)]' : 'text-[var(--text-red-500)]';
                cell.append(arrow);
            }
            cell.title = runner?.runner ?? '';
            cell.dataset.livePrice = value;
            cell.dataset.horseracingOddsTooltip = `${number(runner?.initialBackOdds)} → ${value}`;
            if (changed) {
                cell.classList.add('!bg-[var(--surface-amber-100)]');
                setTimeout(() => cell.classList.remove('!bg-[var(--surface-amber-100)]'), 650);
            }
        });
        row.querySelectorAll('[data-action="prediction"]').forEach(button => { button.disabled = race.status === 'Finished' || race.market_status === 'SUSPENDED' || race.timestamp <= Date.now() / 1000; });
        if (activeModal?.matchId === race.id) renderModal();
        dashboard.dataset.lastOddsAppliedAt = String(Date.now());
        dashboard.dataset.lastOddsSentAt = String(race.sent_at);
    });
    const syncLiveRaces = watchHorseOdds(liveBook, () => markets ? [] : [...dashboard.querySelectorAll('[data-match-id]')]
        .filter(row => horseOddsSubscriptionAllowed(parse(row.dataset.horseracingMarket)))
        .map(row => row.dataset.matchId));
    let refreshInterval = 100;
    document.querySelector("[data-horseracing-speeds]")?.addEventListener("click", (event) => {
        const button = event.target.closest("[data-speed]"); if (!button) return;
        refreshInterval = Math.min(100, Number(button.dataset.speed));
        document.querySelectorAll("[data-horseracing-speeds] button").forEach((item) => { item.classList.toggle("active",item === button); item.classList.toggle("bg-[var(--surface-heading)]",item === button); item.classList.toggle("!text-white",item === button); });
    });
    function scheduleRefresh() {
        if (loading) { refreshPending = true; return; }
        if (refreshTimer !== null) return;
        const delay = lastRefreshStartedAt === null ? 0 : Math.max(0, refreshInterval - (Date.now() - lastRefreshStartedAt));
        refreshTimer = window.setTimeout(() => { refreshTimer = null; load(); }, delay);
    }
    async function load({ append = false, reset = false, prediction = null } = {}) {
        if (reset && !markets) {
            content()?.classList.add('fixtures-loading');
            content()?.setAttribute('aria-busy', 'true');
        }
        if (loading) {
            if (reset || prediction) {
                pendingAction = { reset: reset || pendingAction?.reset === true, prediction: prediction ?? pendingAction?.prediction ?? null };
                if (reset) appendPending = false;
                else if (loading === 'append') appendPending = true;
                readRequest?.abort();
            } else if (append) {
                appendPending = true;
            } else {
                refreshPending = true;
            }
            return;
        }
        if (document.visibilityState !== 'visible' && !reset && !prediction) { refreshPending = true; return; }
        const page = append ? Number(loader()?.dataset.nextPage) : 1;
        if (append && (loader()?.dataset.hasMore !== 'true' || !Number.isSafeInteger(page) || page < 2)) return;
        if (!append && refreshTimer !== null) {
            window.clearTimeout(refreshTimer);
            refreshTimer = null;
            refreshPending = false;
        }
        loading = append ? 'append' : 'refresh';
        lastRefreshStartedAt = Date.now();
        readRequest = prediction ? null : new AbortController();
        const perPage = append || reset ? 20 : loadedPages * 20;
        const params = { type: selectedFilter, page, per_page: perPage, append };
        if (prediction) params.prediction = prediction;
        if (!append && !reset && !prediction && !markets) params._fixture_versions = fixtureVersions(content());
        if (params._fixture_versions && dashboard.dataset.sourceMethod !== 'POST' && JSON.stringify(params._fixture_versions).length > 2500) delete params._fixture_versions;
        const text = loader()?.querySelector('[data-lazy-loader-text]');
        if (text) text.textContent = (globalThis.bfTranslations?.["Loading races…"] ?? "Loading races…");
        try {
            const url = new URL(dashboard.dataset.sourceUrl, window.location.origin);
            const options = { headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf, 'X-Requested-With': 'XMLHttpRequest' }, cache: 'no-store', signal: readRequest?.signal };
            if (dashboard.dataset.sourceMethod === 'POST') { options.method = 'POST'; options.headers['Content-Type'] = 'application/json'; options.body = JSON.stringify(params); }
            else Object.entries(params).forEach(([key, value]) => url.searchParams.set(key, value === true ? '1' : value === false ? '0' : typeof value === 'object' ? JSON.stringify(value) : String(value)));
            const response = await fetch(url, options);
            if (response.status === 401) { window.location.assign(dashboard.dataset.loginUrl); return; }
            if (!response.ok) throw new Error((globalThis.bfTranslations?.["Unable to load races. Please try again."] ?? "Unable to load races. Please try again."));
            const result = await response.json();
            if (readRequest?.signal.aborted) return;
            feedMonitor.update(result.feed);
            hideOddsTooltip();
            const target = content();
            const priceKey = (cell) => `${cell.closest('[data-match-id]')?.dataset.matchId}:${cell.getAttribute('title') ?? 'favorite'}`;
            const priorPrices = new Map([...target.querySelectorAll('[data-horseracing-odds-tooltip]')].map((cell) => [priceKey(cell), cell.textContent.trim()]));
            const scrollLeft = target.closest('.overflow-x-auto')?.scrollLeft ?? target.scrollLeft;
            if (append) {
                target.querySelector('[data-horseracing-empty]')?.remove();
                const fragment = document.createElement('template');
                fragment.innerHTML = markets ? `<table><tbody>${result.html}</tbody></table>` : result.html;
                const nodes = markets ? [...fragment.content.querySelector('tbody').children] : [...fragment.content.children];
                if (!markets && nodes[0]?.dataset.leagueHeader === [...target.querySelectorAll('[data-league-header]')].at(-1)?.dataset.leagueHeader) nodes.shift()?.remove();
                if (!markets) target.append(...(fragment.content.querySelector('.fixtures-container') ?? fragment.content).childNodes);
                else nodes.forEach((node) => target.append(node));
                loadedPages++;
            } else {
                if (markets) {
                    const fragment = document.createElement('template');
                    fragment.innerHTML = `<table><tbody>${result.html}</tbody></table>`;
                    updateFixtureRows(target, fragment.content.querySelector('tbody'));
                }
                else {
                    const fragment = document.createElement('template'); fragment.innerHTML = result.html;
                    updateFixtureRows(target, fragment.content.querySelector('.fixtures-container'));
                }
                if (reset) loadedPages = 1;
            }
            const overflow = target.closest('.overflow-x-auto') ?? target; overflow.scrollLeft = scrollLeft;
            target.querySelectorAll('[data-horseracing-odds-tooltip]').forEach((cell) => {
                const old = priorPrices.get(priceKey(cell));
                if (old != null && old !== cell.textContent.trim()) {
                    cell.classList.add('!bg-[var(--surface-amber-100)]', 'dark:!bg-amber-950');
                    setTimeout(() => cell.classList.remove('!bg-[var(--surface-amber-100)]', 'dark:!bg-amber-950'), 650);
                }
            });
            syncLiveRaces();
            liveBook.replay();
            loader().dataset.hasMore = result.has_more ? 'true' : 'false';
            const previousNextPage = loader().dataset.nextPage;
            loader().dataset.nextPage = result.has_more ? String(loadedPages + 1) : '';
            loader().classList.toggle('hidden', !result.has_more);
            loader().hidden = !result.has_more;
            if (previousNextPage !== loader().dataset.nextPage) {
                paginationObserver.unobserve(loader());
                if (result.has_more) paginationObserver.observe(loader());
            }
            dashboard.querySelector('[data-horseracing-error]')?.remove();
            if (activeModal) {
                const opened = activeModal;
                const visibleRow = [...dashboard.querySelectorAll('[data-match-id]')].find((row) => row.dataset.matchId === opened.matchId);
                if (!visibleRow) {
                    const detailResponse = await fetch(opened.row.dataset.horseracingMatchUrl, {headers: {Accept: 'application/json'}, cache: 'no-store', signal: readRequest?.signal});
                    if (detailResponse.ok) {
                        const detail = await detailResponse.json();
                        opened.row.dataset.horseracingMarket = JSON.stringify(detail.market);
                        opened.row.dataset.horseracingPrediction = JSON.stringify(detail.prediction);
                    }
                }
                if (activeModal === opened) renderModal();
            }
        } catch (error) {
            if (error.name !== 'AbortError') {
                feedMonitor.failed();
                showError(error.message);
                if (prediction && activeModal?.action === 'prediction') renderModal();
            }
        } finally {
            readRequest = null;
            loading = false;
            content()?.classList.remove('fixtures-loading');
            content()?.removeAttribute('aria-busy');
            const text = loader()?.querySelector('[data-lazy-loader-text]');
            if (text) text.textContent = (globalThis.bfTranslations?.["↓ Scroll for more races ↓"] ?? "↓ Scroll for more races ↓");
            const pendingBounds = appendPending && !pendingAction && loader()?.dataset.hasMore === 'true' && !document.hidden
                ? loader().getBoundingClientRect() : null;
            if (!pendingAction) appendPending = false;
            if (pendingAction) {
                const action = pendingAction; pendingAction = null; load(action);
            } else if (pendingBounds && pendingBounds.top <= window.innerHeight + 100 && pendingBounds.bottom >= -100) {
                load({ append: true });
            } else if (refreshPending && document.visibilityState === 'visible') {
                refreshPending = false; scheduleRefresh();
            }
        }
    }
    function closeModal() {
        const modal = dashboard.querySelector('#horseracingModal');
        const wasOpen = activeModal !== null || (modal && !modal.classList.contains('hidden'));
        modal?.classList.add('hidden');
        modal?.classList.remove('flex');
        activeModal = null;
        if (wasOpen && !document.querySelector('dialog[open], #subscriptionModal, [aria-modal="true"]:not(.hidden), .panel-expanded')) {
            document.body.classList.remove('!overflow-hidden');
            document.documentElement.classList.remove('!overflow-hidden');
        }
    }
    function renderModal() {
        if (!activeModal) return;
        const rows = [...dashboard.querySelectorAll('[data-match-id]')];
        const row = rows.find((candidate) => candidate.dataset.matchId === activeModal.matchId && (!activeModal.marketId || candidate.dataset.marketId === activeModal.marketId)) ?? activeModal.row;
        if (!row) { closeModal(); return; }
        activeModal.row = row.cloneNode(true);
        const modal = dashboard.querySelector('#horseracingModal');
        const panel = modal.querySelector('[data-horseracing-modal-panel]');
        const scrollTop = panel.scrollTop;
        let title = ''; let body = '';
        if (activeModal.action === 'chart') {
            const data = parse(row.dataset.horseracingMarket); title = `${data.title ?? (globalThis.bfTranslations?.["Race Winner"] ?? "Race Winner")} · Odds Movement`;
            if (data.locked) body = `<p>${(globalThis.bfTranslations?.["Login with an active subscription to view odds."] ?? "Login with an active subscription to view odds.")}</p>`;
            else body = (data.runners ?? []).map((runner) => {
                const initial = Number(runner.initialBackOdds ?? 0); const current = Number(runner.currentBackOdds ?? 0);
                // The local price-history chart is replaced by the provider image, as on Football.
                // const history = horseMonitoringHistory(runner);
                // const values = history.map((point) => Number(point.odds));
                // const minimum = Math.min(...values); const maximum = Math.max(...values); const range = maximum - minimum || 1;
                // const points = values.map((value, index) => `${10 + index * 380 / Math.max(1, values.length - 1)},${90 - (value - minimum) / range * 70}`).join(' ');
                const origin = initial > 1 ? `<p class="mt-1 text-xs text-[rgb(var(--text-muted))]">${runner.opening_odds_source === 'first_observed' ? (globalThis.bfTranslations?.["First price observed during monitoring"] ?? "First price observed during monitoring") : (globalThis.bfTranslations?.["Liquidity-supported opening"] ?? "Liquidity-supported opening")}</p>` : '';
                const chart = `<img src="${escape(dashboard.dataset.marketChartUrl + '?marketId=' + row.dataset.matchId + '&selectionId=' + runner.runnerId)}" alt="Market Chart">`;
                return `<section class="mb-4 rounded-xl border border-[var(--border-control)] p-4"><h3 class="font-bold">${escape(runner.runner)}</h3><p class="mt-1 text-sm">Opening ${number(initial)} → Current ${number(current)}</p>${origin}${renderOddsHistory(runner)}${chart}</section>`;
            }).join('') || `<p>${(globalThis.bfTranslations?.["Market data is not available yet."] ?? "Market data is not available yet.")}</p>`;
        } else if (activeModal.action === 'prediction') {
            const data = parse(row.dataset.horseracingPrediction); title = (globalThis.bfTranslations?.["Race Predictions"] ?? "Race Predictions");
            const total = Object.values(data.counts ?? {}).reduce((sum, count) => sum + Number(count), 0);
            body = `<p class="mb-4 text-sm">${data.locked ? (globalThis.bfTranslations?.["Voting closes at the off time."] ?? "Voting closes at the off time.") : data.vote ? (globalThis.bfTranslations?.["Your prediction has been recorded."] ?? "Your prediction has been recorded.") : (globalThis.bfTranslations?.["Who will win this race?"] ?? "Who will win this race?")}</p><div class="grid gap-3">${Object.entries(data.choices ?? {}).map(([value, label]) => `<button type="button" data-action="vote" data-value="${escape(value)}" ${data.locked || data.vote ? 'disabled' : ''} class="rounded-xl border border-[var(--border-brand-5-5)] p-3 text-left disabled:cursor-default ${data.vote === value ? 'bg-[var(--surface-brand-0-2)] text-[rgb(var(--primary))]' : ''}"><b>${escape(label)}</b><span class="float-right">${Number(data.counts?.[value] ?? 0)} votes · ${total ? Math.round(Number(data.counts?.[value] ?? 0) / total * 100) : 0}%</span></button>`).join('')}</div>`;
        } else {
            const data = parse(row.dataset.horseracingMarket); title = data.title ?? (globalThis.bfTranslations?.["Race Details"] ?? "Race Details");
            body = `<p class="mb-4 text-sm">🏇 ${escape(data.status)} · ${escape(globalThis.bfTranslations?.[data.minutes] ?? data.minutes)}</p>`;
            if (data.locked) body += `<p>${(globalThis.bfTranslations?.["Login with an active subscription to view odds."] ?? "Login with an active subscription to view odds.")}</p>`;
            else body += `<p class="mb-3 text-xs">${globalThis.bfTranslations?.['Matched'] ?? 'Matched'}: ${matchedMoney(matchedBook(data.runners ?? []))} · GBP · ${globalThis.bfTranslations?.['Volume updates about once a minute'] ?? 'Volume updates about once a minute'}</p><div class="overflow-x-auto"><table class="w-full text-left text-sm"><thead><tr>${['Selection', 'Opening', (globalThis.bfTranslations?.["Back"] ?? "Back"), 'Size', (globalThis.bfTranslations?.["Lay"] ?? "Lay"), 'Size'].map((label) => `<th class="px-2 py-2">${label}</th>`).join('')}</tr></thead><tbody>${(data.runners ?? []).map((runner) => {
                const initial = Number(runner.initialBackOdds ?? 0); const current = Number(runner.currentBackOdds ?? runner.backOdds ?? 0);
                const arrow = initial > 0 && current > 0 ? current > initial ? ' ↑' : current < initial ? ' ↓' : '' : '';
                return `<tr class="border-t border-[var(--border-neutral-5-2)]"><td class="px-2 py-3">${escape(runner.runner)}${String(runner.runnerId) === String(data.indicators?.favorite_id) ? " ⭐" : ""}${renderMatchedVolume(runner)}${renderOddsHistory(runner)}</td>${[initial, current, runner.backSize, runner.layOdds, runner.laySize].map((value, index) => `<td ${index === 1 && current > 0 ? `tabindex="0" data-horseracing-odds-tooltip="${number(initial)} → ${number(current)}"` : ''} class="whitespace-nowrap px-2 py-3 font-semibold ${index === 1 ? 'bg-[var(--surface-brand-0)] text-[rgb(var(--text-main))]' : index === 3 ? 'bg-[var(--surface-danger-0)] text-[var(--text-danger-70)]' : ''}">${(index === 2 || index === 4) && Number.isFinite(Number(value)) && Number(value) >= 0 ? Number(value).toFixed(2) : number(value)}${index === 1 ? arrow : ''}</td>`).join('')}</tr>`;
            }).join('')}</tbody></table></div><a class="mt-4 inline-block rounded-xl bg-[var(--surface-heading)] px-4 py-2 text-sm font-bold text-white" href="${escape(row.dataset.horseracingMatchUrl)}">${(globalThis.bfTranslations?.["Race markets &amp; charts →"] ?? "Race markets &amp; charts →")}</a>`;
        }
        hideOddsTooltip();
        if (activeModal.action === 'market') {
            const data = parse(row.dataset.horseracingMarket);
            if (!data.locked) {
                const indicator = data.indicators ?? {};
                const backPercent = indicator.favorite_back_percent ?? null;
                const layPercent = indicator.favorite_lay_percent ?? null;
                body += `<section class="mt-5"><h3 class="mb-2 font-bold">${(globalThis.bfTranslations?.["Available Liquidity Distribution"] ?? "Available Liquidity Distribution")}</h3><p class="mb-2 text-xs">${escape(globalThis.bfTranslations?.["Favorite"] ?? "Favorite")}: ${escape(indicator.favorite_name ?? "—")}</p><p class="mb-2 text-xs">${(globalThis.bfTranslations?.["Sizes are available offers, not matched trades."] ?? "Sizes are available offers, not matched trades.")}</p><div class="flex overflow-hidden rounded-lg text-center text-xs text-white"><div class="bg-[var(--surface-primary)] p-2" style="width:${backPercent ?? 0}%">${(globalThis.bfTranslations?.["Back"] ?? "Back")} ${backPercent === null ? '—' : backPercent.toFixed(0) + '%'}</div><div class="bg-[var(--surface-accent-25-2)] p-2" style="width:${layPercent ?? 0}%">${(globalThis.bfTranslations?.["Lay"] ?? "Lay")} ${layPercent === null ? '—' : layPercent.toFixed(0) + '%'}</div></div><div class="mt-4 grid grid-cols-2 gap-3 text-sm sm:grid-cols-4">${[ ["Balance",indicator.balance], [(globalThis.bfTranslations?.["Size momentum"] ?? "Size momentum"),indicator.momentum], [(globalThis.bfTranslations?.["Size delta"] ?? "Size delta"),`${Number(indicator.delta ?? 0).toFixed(1)}%`], ["Volatility",indicator.volatility] ].map(([label,value])=>`<div class="rounded-lg border border-[var(--border-control)] p-3"><small>${label}</small><b class="block">${escape(value ?? "—")}</b></div>`).join("")}</div></section>`;
            }
            body += `<details class="mt-5 border-t border-[var(--border-control)] pt-3"><summary class="cursor-pointer font-bold">Terms</summary><dl class="space-y-2 py-3 text-sm"><dt class="font-bold">${(globalThis.bfTranslations?.["Balance"] ?? "Balance")}</dt><dd>${(globalThis.bfTranslations?.["Back heavy above 58%; Lay heavy below 42%."] ?? "Back heavy above 58%; Lay heavy below 42%.")}</dd><dt class="font-bold">${(globalThis.bfTranslations?.["Momentum"] ?? "Momentum")}</dt><dd>${(globalThis.bfTranslations?.["Change in the favorite runner’s back size: strong above 10%, directional above 3%."] ?? "Change in the favorite runner’s back size: strong above 10%, directional above 3%.")}</dd><dt class="font-bold">${(globalThis.bfTranslations?.["Delta"] ?? "Delta")}</dt><dd>${(globalThis.bfTranslations?.["Percentage change in the current favorite runner’s back size."] ?? "Percentage change in the current favorite runner’s back size.")}</dd><dt class="font-bold">${(globalThis.bfTranslations?.["Volatility"] ?? "Volatility")}</dt><dd>${(globalThis.bfTranslations?.["Standard deviation of log odds returns over the latest ten seconds."] ?? "Standard deviation of log odds returns over the latest ten seconds.")}</dd></dl></details>`;
        }
        const modalFragment = document.createElement('template');
        modalFragment.innerHTML = `<div class="relative mb-5 flex items-center justify-between gap-3 pr-16"><h2 id="horseracingModalTitle" class="text-lg font-extrabold">${escape(title)}</h2><button type="button" data-action="expand-modal" aria-label="Expand" class="absolute right-10 top-0 text-xl">↗</button><button type="button" data-action="close-modal" aria-label="${(globalThis.bfTranslations?.["Close"] ?? "Close")}" class="absolute right-0 top-0 px-2 text-2xl">×</button></div>${body}`;
        updateFixtureRows(panel, modalFragment.content);
        panel.scrollTop = scrollTop;
        modal.classList.remove('hidden');
        modal.classList.add('flex');
        document.body.classList.add('!overflow-hidden');
        document.documentElement.classList.add('!overflow-hidden');
    }
    filters?.addEventListener('click', (event) => {
        const button = event.target.closest('[data-filter]'); if (!button) return;
        selectedFilter = button.dataset.filter;
        filters.querySelectorAll('[data-filter]').forEach((item) => item.classList.toggle('active', item === button));
        closeModal(); load({ reset: true });
    });
    dashboard.addEventListener('click', async (event) => {
        const button = event.target.closest('[data-action]');
        if (event.target.id === 'horseracingModal') { closeModal(); return; }
        if (!button) {
            const row = event.target.closest('[data-horseracing-match-url]');
            if (row && !event.target.closest('a, button, input, select, textarea, [role="dialog"]')) {
                window.location.assign(row.dataset.horseracingMatchUrl);
            }
            return;
        }
        if (button.dataset.requiresLogin === 'true') { window.location.assign(button.dataset.loginUrl); return; }
        const action = button.dataset.action;
        if (action === 'expand-modal') { const panel = dashboard.querySelector('[data-horseracing-modal-panel]'); panel.classList.toggle('max-w-3xl'); panel.classList.toggle('max-w-6xl'); return; }
        if (action === 'close-modal') { closeModal(); return; }
        const row = button.closest('[data-match-id]');
        if (action === 'open-match') { window.location.assign(row.dataset.horseracingMatchUrl); return; }
        if (['prediction', 'market', 'chart'].includes(action)) { activeModal = { action, matchId: row.dataset.matchId, marketId: row.dataset.marketId ?? null, row: row.cloneNode(true) }; renderModal(); return; }
        if (action === 'vote' && activeModal) { button.disabled = true; await load({ prediction: { match_id: activeModal.matchId, poll: 'winner', value: button.dataset.value } }); return; }
        if (action !== 'favorite' || button.disabled) return;
        button.disabled = true;
        try {
            const response = await fetch(dashboard.dataset.favoriteUrl, { method: 'POST', headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': csrf }, body: JSON.stringify({ sport: 'horseracing', event_key: button.dataset.eventKey, event_id: button.dataset.eventId, team1: button.dataset.team1, team2: button.dataset.team2, start_timestamp: button.dataset.startTimestamp }) });
            if (response.status === 401) { window.location.assign(button.dataset.loginUrl); return; }
            if (!response.ok) throw new Error((globalThis.bfTranslations?.["Unable to save favorite. Please try again."] ?? "Unable to save favorite. Please try again."));
            await load();
        } catch (error) { showError(error.message); }
        finally { button.disabled = false; }
    });
    document.addEventListener('keydown', (event) => { if (event.key === 'Escape') closeModal(); });
    const paginationObserver = new IntersectionObserver((entries) => { if (entries.some((entry) => entry.isIntersecting)) load({ append: true }); }, { rootMargin: '100px' });
    paginationObserver.observe(loader());
    document.addEventListener('visibilitychange', () => { if (document.visibilityState === 'visible') scheduleRefresh(); });
    const feedMonitor = watchRacingFeed(dashboard, scheduleRefresh, 'horseracing', { onTick: markets ? scheduleRefresh : () => {} });
}

// function horseMonitoringHistory(runner) {
//     const opening = Number(runner.initialBackOdds);
//     const startsAt = Number(runner.initialBackOddsTimestamp);
//     if (!(Number.isFinite(opening) && opening > 1 && startsAt > 0)) return [];
//     const history = (runner.backOddsHistory ?? []).filter(point => Number.isFinite(Number(point.odds)) && Number(point.odds) > 1 && Number(point.timestamp) >= startsAt);
//     return history.length > 12 ? [history[0], ...history.slice(-11)] : history;
// }
// function horseSparkline(history) {
//     const values = (history ?? []).filter(p => Number(p.timestamp) >= Date.now()/1000 - 30 && Number(p.odds) > 0).slice(-8).map(p => Number(p.odds));
//     if (values.length < 2 || Math.max(...values) === Math.min(...values)) return '<svg class="sparkline" viewBox="0 0 100 20" aria-label="No recent odds movement"><path class="sparkline-path flat" d="M0 10 L100 10"/></svg>';
//     const min = Math.min(...values); const range = Math.max(...values) - min;
//     const direction = values.at(-1) < values[0] ? 'down' : values.at(-1) > values[0] ? 'up' : 'flat';
//     const path = values.map((value,i) => `${i ? 'L' : 'M'}${(i/(values.length-1)*100).toFixed(2)} ${(18-(value-min)/range*16).toFixed(2)}`).join(' ');
//     return `<svg class="sparkline" viewBox="0 0 100 20" preserveAspectRatio="none" aria-label="Recent back odds trend"><path class="sparkline-path ${direction}" d="${path}"/></svg>`;
// }
const horseDetail = document.querySelector('[data-horse-detail]');
if (horseDetail) {
    const monitoringOpening = true;
    const estimatedPressure = horseDetail.dataset.raceSport === 'horseracing';
    let pressureSignature = '';
    let detail = JSON.parse(horseDetail.dataset.horsePayload);
    let selectedMarket = 'WIN';
    let timer = null; let loading = false; let queued = false;
    let redirecting = false;
    const lastPrices = new Map(); const lastBadges = new Map();
    const escapeHorse = value => String(value ?? '').replace(/[&<>"']/g,c=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[c]));
    const price = value => Number(value)>0 ? Number(value).toFixed(2) : '—';
    const container = horseDetail.querySelector('#runners-container');
    const status = horseDetail.querySelector('[data-horse-status]');
    const liveBook = createHorseOddsBook(id => String(detail.race.id) === id, race => {
        if (detail.market.locked || Number(detail.race.version ?? 0) > race.version) return;
        const previous = detail.markets.flatMap(market => market.runners);
        const runners = mergeHorseRunners(previous, race.runners, race.sent_at);
        const types = [...new Set(runners.map(runner => runner.marketType))];
        detail.markets = types.map(type => ({ type, runners: runners.filter(runner => runner.marketType === type) }));
        detail.market.runners = runners.filter(runner => runner.marketType === 'WIN');
        detail.market.indicators = { ...detail.market.indicators, ...race.indicators };
        detail.race = { ...detail.race, version: race.version, status: race.status, market_status: race.market_status };
        renderRunners();
        horseDetail.dataset.lastOddsAppliedAt = String(Date.now());
        horseDetail.dataset.lastOddsSentAt = String(race.sent_at);
    });
    const syncDetailOdds = watchHorseOdds(liveBook, () => horseOddsSubscriptionAllowed({ ...detail.race, locked: detail.market.locked }) ? [detail.race.id] : []);

    function countdown() {
        syncDetailOdds();
        const el = horseDetail.querySelector('#countdown-timer');
        const seconds = Math.max(0, Math.floor((Date.parse(detail.race.start_time)-Date.now())/1000));
        let text; let color = 'text-[rgb(var(--text-muted))]';
        if (detail.race.status === 'Finished') { text = (globalThis.bfTranslations?.["Race Finished"] ?? "Race Finished"); }
        else if (!seconds) { text = (globalThis.bfTranslations?.["Race Started"] ?? "Race Started"); color = "text-[var(--text-red-600)] animate-pulse"; }
        else if (seconds < 300) { text = `Starts in ${Math.floor(seconds/60)}:${String(seconds%60).padStart(2,'0')}`; color = seconds < 60 ? "text-[var(--text-red-600)] animate-pulse" : 'text-[var(--text-orange-600)]'; }
        else { const minutes = Math.floor(seconds/60); text = minutes >= 60 ? `Starts in ${Math.floor(minutes/60)}h ${minutes%60}m` : `Starts in ${minutes} min`; if (seconds <= 600) color = 'text-[var(--text-blue-600)]'; }
        if (detail.race.available === false && Date.now() >= Date.parse(detail.race.available_at) && timer === null && !loading) {
            scheduleDetail();
        }
        el.textContent = text; el.className = `text-xs font-semibold ${color}`;
        if (estimatedPressure) {
            const market = detail.markets.find(m => m.type === selectedMarket) ?? detail.markets[0];
            const signature = JSON.stringify([seconds <= 300, ...(market?.runners ?? []).map(r => horsePressureStatus(r.estimated_pressure, detail.race.start_time))]);
            if (signature !== pressureSignature) {
                pressureSignature = signature;
                const panels = container.querySelectorAll('[data-estimated-pressure]');
                preserveLiveLayout(container, () => {
                    panels.forEach((panel, index) => {
                        const next = document.createElement('template');
                        next.innerHTML = renderHorseMarketPressure(market?.runners[index]?.estimated_pressure, detail.race.start_time, Date.now(), market?.runners[index]);
                        updateFixtureRows(panel, next.content, { preserveScroll: false });
                    });
                }, { reserveRows: true });
            }
        }

    }
    function renderRunners() {
        status.textContent = detail.race.status === 'Finished' ? 'Finished' : detail.race.market_status === 'SUSPENDED' ? 'Suspended' : 'Upcoming';
        if (detail.market.locked) {
            container.innerHTML = detail.race.available === false ? `<p class="p-8 text-center">${(globalThis.bfTranslations?.["Race details and odds become available five minutes before the start."] ?? "Race details and odds become available five minutes before the start.")}</p>` : `<p class="p-8 text-center">${(globalThis.bfTranslations?.["🔒 Log in with an active subscription to view race odds."] ?? "🔒 Log in with an active subscription to view race odds.")}</p>`;
            countdown(); return;
        }
        const market = detail.markets.find(m => m.type === selectedMarket) ?? detail.markets[0];
        if (!market) { container.innerHTML = `<p class="p-8 text-center">${(globalThis.bfTranslations?.["No runner data available."] ?? "No runner data available.")}</p>`; return; }
        selectedMarket = market.type;
        let matchedTotal = horseDetail.querySelector('[data-matched-total]');
        if (!matchedTotal) { matchedTotal = document.createElement('p'); matchedTotal.dataset.matchedTotal = ''; matchedTotal.className = 'mb-3 text-xs'; container.parentElement.before(matchedTotal); }
        matchedTotal.textContent = `${globalThis.bfTranslations?.['Matched'] ?? 'Matched'}: ${matchedMoney(matchedBook(market.runners))} · GBP · ${globalThis.bfTranslations?.['Volume updates about once a minute'] ?? 'Volume updates about once a minute'}`;
        const raceInflow = market.runners.find(runner => runner.matched_volume?.race_new_5m != null)?.matched_volume;
        if (raceInflow && Date.now() / 1000 - raceInflow.observed_at <= 90) {
            matchedTotal.textContent += ` · ${globalThis.bfTranslations?.['Market inflow, last 5m'] ?? 'Market inflow, last 5m'}: +${matchedMoney(raceInflow.race_new_5m)}`;
        }
        const selectors = horseDetail.querySelector('[data-horse-markets]');
        const types = [...new Set(detail.markets.map(item=>item.type))];
        if (JSON.stringify([...selectors.querySelectorAll('button')].map(button=>button.dataset.horseMarket)) !== JSON.stringify(types)) {
            selectors.innerHTML = types.map(type=>`<button type="button" data-horse-market="${escapeHorse(type)}" class="rounded-full border border-[var(--border-control)] px-3 py-1 text-xs font-semibold [&.active]:bg-[var(--surface-heading)] [&.active]:text-white">${escapeHorse(type)}</button>`).join('');
        }
        horseDetail.querySelectorAll('[data-horse-market]').forEach(button=>button.classList.toggle('active',button.dataset.horseMarket === selectedMarket));
        const ranks = horseFavouriteRanks(market.runners, monitoringOpening);
        if (estimatedPressure) market.runners = orderHorseFavourites(market.runners, ranks);
        const maximum = Math.max(0,...market.runners.map(r=>Number(r.pressure_amount ?? 0)));
        const historyScroll = captureOddsHistoryScroll(container);
        const nextRunners = document.createElement('template');
        nextRunners.innerHTML = market.runners.map(runner => {
            const key = `${runner.marketId ?? selectedMarket}|${runner.runnerId}|${runner.handicap ?? 0}`;
            const rank = ranks[String(runner.runnerId)];
            const label = rank ? ['',(globalThis.bfTranslations?.["🥇 1st Favourite"] ?? "🥇 1st Favourite"),(globalThis.bfTranslations?.["🥈 2nd Favourite"] ?? "🥈 2nd Favourite"),(globalThis.bfTranslations?.["🥉 3rd Favourite"] ?? "🥉 3rd Favourite")][rank] : '—';
            const badgeChanged = lastBadges.has(key) && lastBadges.get(key) !== rank;
            lastBadges.set(key,rank);
            const badge = `<span class="fav-badge ${rank ? `fav-${rank}` : 'fav-none'} ${badgeChanged ? 'badge-changed' : ''}">${label}</span>`;
            const previous = lastPrices.get(key);
            const boxes = [['back',Number(runner.currentBackOdds), Number(runner.previousBackOdds)],['lay',Number(runner.layOdds),Number(runner.previousLayOdds)]].map(([side,current,prior],index) => {
                const movement = estimatedPressure ? horseOddsMovement(runner, side) : null;
                const comparison = movement?.baseline ?? (side === 'back' && monitoringOpening ? Number(runner.initialBackOdds) : (previous?.[side] ?? prior));
                const change = movement ?? analyzeHorseChange(comparison,current);
                const tickChange = analyzeHorseChange(previous?.[side] ?? prior,current);
                const size = Number(runner[`${side}Size`] ?? 0);
                const sizeChanged = previous !== undefined && previous[`${side}Size`] !== size;
                const fresh = previous !== undefined && previous[side] !== current && detail.race.market_status !== 'SUSPENDED';
                const flash = fresh ? `flash-${estimatedPressure ? change.direction : tickChange.direction}` : !estimatedPressure && sizeChanged ? 'flash-size' : '';
                const history = side === 'back' ? renderOddsHistory(runner) : change.direction !== 'flat' && Math.abs(change.pct) > 0.1 ? `<div class="odds-history"><span class="old-value">${price(comparison)}</span>→<span class="new-value">${price(current)}</span></div>` : '';
                const percent = change.arrow ? `<span class="change-pct ${change.direction}">${change.pct>0?'+':''}${change.pct.toFixed(1)}%</span>` : '';
                const bolt = fresh && Math.abs(tickChange.pct)>=8 ? '<span class="sharp-change">⚡</span>' : '';
                const tooltip = estimatedPressure ? `Baseline ${price(comparison)} → Current ${price(current)}` : side === 'back' ? `${monitoringOpening ? 'Opening' : 'Initial'} ${price(runner.initialBackOdds)} → Current ${price(current)}` : `Previous ${price(comparison)} → Current ${price(current)}`;
                return `<div data-group-key="${side}" class="odd-box ${side}-box ${flash}" data-label="${side === 'back' ? (globalThis.bfTranslations?.["Back"] ?? "Back") : (globalThis.bfTranslations?.["Lay"] ?? "Lay")}" tabindex="0" data-horseracing-odds-tooltip="${tooltip}">${bolt}<div class="odd-value">${price(current)}${change.arrow ? `<span class="change-arrow ${change.direction} ${Math.abs(change.pct)>=5?'double':''}">${change.arrow}</span>` : ''}</div>${estimatedPressure ? '' : `<div class="text-[11px] font-semibold" data-available-size="${side}">${globalThis.bfTranslations?.["Size"] ?? "Size"} ${size.toLocaleString(undefined,{maximumFractionDigits:2})}</div>`}${history}${percent}${index===0?`<div class="market-chart-slot mt-2 w-full"><img src="${escapeHorse(horseDetail.dataset.marketChartUrl + '?marketId=' + detail.race.id + '&selectionId=' + runner.runnerId)}" alt="Market Chart"></div>`:''}</div>`;
            }).join('');
            lastPrices.set(key,{back:Number(runner.currentBackOdds),lay:Number(runner.layOdds),backSize:Number(runner.backSize ?? 0),laySize:Number(runner.laySize ?? 0)});
            const pressure = ['back','lay'].includes(runner.pressure_type) ? runner.pressure_type : 'neutral';
            const amount = Number(runner.pressure_amount ?? 0);
            const width = maximum > 0 ? Math.min(100,amount/maximum*100) : 0;
            const name = escapeHorse(String(runner.runner).replace(/^\d+\.\s*/,''));
            const number = runner.number ?? runner.trap ?? '—';
            return `<div class="runner-row" data-group-key="${escapeHorse(key)}" data-runner-id="${escapeHorse(runner.runnerId)}"><div class="runner-name-mobile"><span>${escapeHorse(number)} ${name}</span>${badge}${renderMatchedVolume(runner)}</div><div class="horse-desktop runner-name flex items-center gap-2 text-sm font-semibold"><span class="text-xs text-[var(--text-gray-400)]">${escapeHorse(number)}</span>${name}${renderMatchedVolume(runner)}</div><div class="horse-desktop text-center">${badge}</div>${boxes}${estimatedPressure ? `<div data-group-key="pressure" class="pressure-container" data-estimated-pressure>${renderHorseMarketPressure(runner.estimated_pressure, detail.race.start_time, Date.now(), runner)}</div>` : `<div class="pressure-container"><div class="pressure-label"><span style="color:${pressure==='back'?'var(--text-success)':pressure==='lay'?'var(--text-danger)':'var(--text-brand-30-2)'}">${pressure==='back'?(globalThis.bfTranslations?.["⬇ BACK"] ?? "⬇ BACK"):pressure==='lay'?(globalThis.bfTranslations?.["⬆ LAY"] ?? "⬆ LAY"):'—'}</span><span>${amount>0?`Available ${amount.toLocaleString(undefined,{maximumFractionDigits:2})}`:(globalThis.bfTranslations?.["No pressure"] ?? "No pressure")}</span></div><div class="pressure-bar-bg"><div class="pressure-bar-fill ${pressure}" style="width:${width}%"></div></div></div>`}</div>`;
        }).join('');
        preserveLiveLayout(container, () => updateFixtureRows(container, nextRunners.content, { preserveScroll: false }), { reserveRows: true });
        restoreOddsHistoryScroll(container, historyScroll);
        countdown();
    }
    async function refreshDetail() {
        if (redirecting) return;
        if (loading || document.visibilityState !== 'visible') { queued = true; return; }
        loading = true;
        try {
            const response = await fetch(horseDetail.dataset.horseUrl, {headers:{Accept:'application/json'},cache:'no-store'});
            if (estimatedPressure && [404, 410].includes(response.status)) {
                const homeUrl = horseDetail.querySelector('[data-horse-home]')?.href;
                if (homeUrl) {
                    redirecting = true;
                    queued = false;
                    clearTimeout(timer);
                    timer = null;
                    window.location.replace(homeUrl);
                    return;
                }
            }
            if (!response.ok) throw new Error((globalThis.bfTranslations?.["Unable to refresh race details."] ?? "Unable to refresh race details."));
            detail = await response.json(); liveBook.replay(); feedMonitor.update(detail.feed); renderRunners(); horseDetail.querySelector('[data-horse-error]').classList.add('hidden');
        } catch (error) { feedMonitor.failed(); const el = horseDetail.querySelector('[data-horse-error]'); el.textContent = error.message; el.classList.remove('hidden'); }
        finally { loading = false; if (queued) { queued = false; scheduleDetail(); } }
    }
    function scheduleDetail() {
        if (redirecting || timer !== null) return;
        const interval = 100;
        timer = setTimeout(()=>{timer=null;refreshDetail();},interval);
    }
    horseDetail.querySelector('[data-horse-markets]')?.addEventListener('click',event=>{const button=event.target.closest('[data-horse-market]'); if(button){selectedMarket=button.dataset.horseMarket;renderRunners();}});
    renderRunners(); setInterval(countdown,1000);
    const feedMonitor = watchRacingFeed(horseDetail, scheduleDetail, horseDetail.dataset.raceSport ?? 'horseracing');
    feedMonitor.update(detail.feed);
    document.addEventListener('visibilitychange',()=>{if(document.visibilityState==='visible')scheduleDetail();});
}
