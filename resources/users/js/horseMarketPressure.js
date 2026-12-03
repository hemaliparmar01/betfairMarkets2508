import { horseOddsMovement } from './horseOddsMovement.js';

const translate = value => globalThis.bfTranslations?.[value] ?? value;
const escape = value => String(value ?? '').replace(/[&<>"']/g, char => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' })[char]);

export function horsePressureStatus(summary, startTime, now = Date.now()) {
    const start = Number(summary?.stops_at) > 0 ? Number(summary.stops_at) * 1000 : Date.parse(startTime);
    if (summary?.status === 'stopped') return 'stopped';
    if (!Number.isFinite(start) || now < start - 600000) return 'waiting';
    if (now >= start) return 'stopped';
    if (!summary || summary.status === 'collecting' || summary.status === 'waiting') return 'collecting';
    const validatedAt = Number(summary.validated_at ?? summary.observed_at);
    if (summary.status === 'stale' || summary.observed_at == null || !Number.isFinite(validatedAt) || now / 1000 - validatedAt > 75) return 'stale';
    return now >= start - 300000 ? 'final-five' : 'monitoring';
}

export function renderHorseMarketPressure(summary, startTime, now = Date.now(), runner = null) {
    const status = horsePressureStatus(summary, startTime, now);
    if (status === 'stopped') {
        return `<div class="rounded-lg border border-[var(--border-control)] p-2 text-xs text-[rgb(var(--text-muted))]" data-pressure-status="stopped">${escape(translate('Pre-race monitoring ended'))}</div>`;
    }
    const active = ['monitoring', 'final-five'].includes(status);
    const stopsAt = Number(summary?.stops_at) > 0 ? Number(summary.stops_at) * 1000 : Date.parse(startTime);
    const finalFive = status === 'stopped' || (Number.isFinite(stopsAt) && now >= stopsAt - 300000);
    const metrics = active ? summary?.total : null;
    const available = metrics?.available === true;
    const amount = value => value !== null && value !== undefined && Number.isFinite(Number(value))
        ? Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 }) : '—';
    const percent = (value, signed = false, digits = 1) => value !== null && value !== undefined && Number.isFinite(Number(value))
        ? `${signed && Number(value) > 0 ? '+' : ''}${Number(value).toFixed(digits)}%` : '—';
    const back = Number(metrics?.back_activity);
    const lay = Number(metrics?.lay_activity);
    const sum = back + lay;
    const hasActivity = available && metrics.back_activity != null && metrics.lay_activity != null
        && Number.isFinite(back) && back >= 0 && Number.isFinite(lay) && lay >= 0 && Number.isFinite(sum) && sum > 0;
    const backShare = hasActivity ? back / sum * 100 : null;
    const layShare = hasActivity ? lay / sum * 100 : null;
    const mixed = available && metrics.mixed;
    const movement = horseOddsMovement(runner ? { ...runner, estimated_pressure: summary } : null);
    const priceEligible = status !== 'stale' && summary?.status !== 'stale';
    const earlyNeutral = status === 'waiting' && priceEligible && movement.current > 1 && movement.baseline > 1 && !movement.arrow;
    const priceOnly = priceEligible && !hasActivity && Boolean(movement.arrow);
    const direction = priceOnly ? (movement.direction === 'down' ? 'BACK' : 'LAY') : available && !mixed ? metrics.direction : 'NEUTRAL';
    const trend = priceOnly ? (direction === 'BACK' ? 'BACK lean (odds)' : 'LAY lean (odds)')
        : !available && !earlyNeutral ? 'NO DATA' : direction === 'BACK' ? 'BACK TREND' : direction === 'LAY' ? 'LAY TREND' : 'NEUTRAL';
    const color = direction === 'BACK' ? 'var(--text-success)' : direction === 'LAY' ? 'var(--text-danger)' : 'var(--text-brand-30-2)';
    const priceTrend = priceEligible && movement.arrow
        ? movement.direction === 'down' ? 'Odds shortening' : 'Odds drifting' : null;
    return `<div class="space-y-2 rounded-lg border border-[var(--border-control)] bg-[rgb(var(--surface))] p-2 text-xs" data-pressure-status="${status}" data-pressure-mode="${hasActivity ? 'activity' : priceOnly || earlyNeutral ? 'odds' : 'unavailable'}">
        <div class="flex flex-wrap items-center justify-between gap-1"><b>${escape(translate('Estimated Market Pressure'))}</b>${hasActivity ? `<span class="rounded bg-[var(--border-control)] px-1.5 py-0.5 text-[10px] text-[rgb(var(--text-muted))]">${escape(translate('System unit'))}</span>` : ''}</div>
        ${finalFive || status === 'stale' || (mixed && hasActivity) ? `<div class="flex flex-wrap items-center justify-between gap-2 text-[10px] text-[rgb(var(--text-muted))]">${finalFive ? `<b>${escape(translate('Final 5 minutes'))}</b>` : ''}${status === 'stale' ? `<span>${escape(translate('Updates delayed'))}</span>` : mixed && hasActivity ? `<span>${escape(translate('Mixed'))}</span>` : ''}</div>` : ''}
        ${priceTrend ? `<div class="font-semibold" style="color:${movement.direction === 'down' ? 'var(--text-success)' : 'var(--text-danger)'}">${movement.arrow} ${escape(translate(priceTrend))}</div>` : ''}
        ${hasActivity ? `<div class="grid grid-cols-2 gap-2"><div class="text-[var(--text-success)]"><b>BACK</b><strong class="block text-lg tabular-nums">${escape(amount(metrics?.back_activity))}</strong></div><div class="text-right text-[var(--text-danger)]"><b>LAY</b><strong class="block text-lg tabular-nums">${escape(amount(metrics?.lay_activity))}</strong></div></div>
        <div class="flex h-2 overflow-hidden rounded-full bg-[var(--border-control)]" aria-hidden="true"><div style="width:${backShare ?? 0}%;background:var(--text-success)"></div><div style="width:${layShare ?? 0}%;background:var(--text-danger)"></div></div>
        <div class="flex justify-between text-[10px] text-[rgb(var(--text-muted))]" aria-label="${escape(translate('Activity split'))}"><span>BACK ${escape(percent(backShare))}</span><span>LAY ${escape(percent(layShare))}</span></div>` : ''}
        <div class="flex items-center justify-between gap-2 border-t border-[var(--border-control)] pt-2 font-bold" style="color:${color}" aria-label="${escape(translate(priceOnly ? priceTrend : 'Net Market Pressure'))}"><span>${escape(translate(trend))}</span>${hasActivity ? `<span class="text-sm tabular-nums">${escape(percent(mixed ? null : metrics?.net, true, 2))}</span>` : ''}</div>
    </div>`;
}
