export const matchedAmount = value => (typeof value === 'number' || (typeof value === 'string' && value.trim() !== '')) && Number.isFinite(Number(value)) && Number(value) >= 0
    ? Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 }) : '—';
const t = label => globalThis.bfTranslations?.[label] ?? label;
export const matchedMoney = value => matchedAmount(value) === '—' ? '—' : `£${matchedAmount(value)}`;
export function matchedBook(runners) {
    const unique = new Map();
    const ids = new Set();
    for (const runner of runners) {
        const key = JSON.stringify([String(runner.marketId ?? ''), String(runner.runnerId ?? ''), Number(runner.handicap ?? 0)]);
        if (runner.marketId == null || runner.runnerId == null || matchedAmount(runner.matched) === '—') return null;
        if (unique.has(key) && unique.get(key) !== Number(runner.matched)) return null;
        ids.add(String(runner.marketId)); unique.set(key, Number(runner.matched));
    }
    return ids.size === 1 && unique.size > 0 ? [...unique.values()].reduce((sum, amount) => sum + amount, 0) : null;
}
export function renderMatchedVolume(runner, now = Date.now() / 1000) {
    const volume = runner.matched_volume ?? {};
    const amount = matchedMoney(runner.matched);
    const share = Number.isFinite(volume.share_pct) ? ` (${volume.share_pct.toFixed(1)}%)` : '';
    let text = `${t('Matched')}: ${amount}${share}`;
    if (amount === '—') text += ` · ${t('Provider volume unavailable')}`;
    else if (volume.new_5m == null) text += ` · ${t('5m history pending')}`;
    else if (now - volume.observed_at > 90) text += ` · ${t('Volume delayed')}`;
    else {
        const share = Number.isFinite(volume.inflow_share_pct) ? ` (${volume.inflow_share_pct.toFixed(1)}%)` : '';
        const direction = volume.direction === 'back' ? t('Back pressure') : volume.direction === 'lay' ? t('Lay pressure') : t('Neutral');
        const width = Math.max(0, Math.min(100, Math.abs(Number(volume.score) || 0)));
        const samples = (volume.trend ?? []).filter(Number.isFinite).slice(-38);
        const min = Math.min(...samples), max = Math.max(...samples);
        const points = samples.map((value, index) => `${(index * 90 / Math.max(1, samples.length - 1)).toFixed(1)},${(19 - (max > min ? (value - min) / (max - min) * 18 : 0)).toFixed(1)}`).join(' ');
        text += ` · 5m +${matchedMoney(volume.new_5m)}${share} · ${direction}`;
        return `<div class="matched-volume-runner" title="GBP · ${t('Volume updates about once a minute')} · ${t('Observed odds and volume signal; not trade direction or a prediction')} · ${Number(volume.window_seconds)}s">${text}<div style="display:flex;gap:8px;align-items:center"><svg width="90" height="22" viewBox="0 0 90 22" aria-label="${t('Matched volume trend')}"><polyline points="${points}" fill="none" stroke="currentColor" stroke-width="2"/></svg><span style="width:80px;height:5px;background:var(--border-control);display:inline-block"><span style="display:block;height:100%;width:${width}%;background:${volume.direction === 'back' ? 'var(--text-success)' : 'var(--text-danger)'}"></span></span></div></div>`;
    }
    return `<div class="matched-volume-runner" title="GBP · ${t('Volume updates about once a minute')}">${text}</div>`;
}
