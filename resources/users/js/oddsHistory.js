const oddsHistoryNumber = new Intl.NumberFormat('en-US', {
    minimumFractionDigits: 2,
    maximumFractionDigits: 6,
    useGrouping: false,
});

export const renderOddsHistory = (runner) => {
    const prices = [];
    let previous = null;
    const history = runner.backOddsHistory ?? runner.history ?? [];
    for (const point of Array.isArray(history) ? history : []) {
        const price = Number(point?.odds);
        if (!Number.isFinite(price) || price <= 1 || price === previous) continue;
        previous = price;
        prices.push(oddsHistoryNumber.format(price));
    }
    if (prices.length === 0) return '';
    const scrollKey = encodeURIComponent(JSON.stringify([runner.marketId ?? '', runner.runnerId ?? runner.runner ?? '', runner.handicap ?? 0]));
    const incomplete = runner.odds_history_incomplete ?? runner.history_incomplete ?? false;
    return `<div data-odds-history class="mt-2 min-w-0 text-left text-xs"><span class="font-semibold text-[var(--text-slate-500)] dark:text-[var(--text-slate-400)]">${(globalThis.bfTranslations?.["Odds history"] ?? "Odds history")}</span><p data-odds-history-scroll="${scrollKey}" class="mt-1 max-h-24 overflow-y-auto break-words font-mono leading-5 text-[var(--text-brand-50-2)] dark:text-[rgb(var(--primary))]">${prices.join(' → ')}</p>${incomplete ? `<p class="mt-1 text-[10px] text-[var(--text-slate-500)] dark:text-[var(--text-slate-400)]">${(globalThis.bfTranslations?.["Earlier movements may be missing from the previously limited history."] ?? "Earlier movements may be missing from the previously limited history.")}</p>` : ''}</div>`;
};

export function captureOddsHistoryScroll(root) {
    return new Map([...root.querySelectorAll('[data-odds-history-scroll]')].map(element => [element.dataset.oddsHistoryScroll, {
        top: element.scrollTop,
        following: element.scrollHeight - element.clientHeight - element.scrollTop <= 4,
    }]));
}

export function restoreOddsHistoryScroll(root, positions = new Map()) {
    for (const element of root.querySelectorAll('[data-odds-history-scroll]')) {
        const previous = positions.get(element.dataset.oddsHistoryScroll);
        element.scrollTop = !previous || previous.following ? element.scrollHeight : previous.top;
    }
}
