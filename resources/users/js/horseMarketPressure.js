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

export function renderHorseMarketPressure(summary, startTime, now = Date.now()) {
    const status = horsePressureStatus(summary, startTime, now);
    const active = ['monitoring', 'final-five', 'stopped'].includes(status);
    const metrics = active ? summary?.total : null;
    const amount = value => value !== null && value !== undefined && Number.isFinite(Number(value)) ? Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 }) : '—';
    const percent = (value, signed = false, digits = 2) => value !== null && value !== undefined && Number.isFinite(Number(value))
        ? `${signed && Number(value) > 0 ? '+' : ''}${Number(value).toFixed(digits)}%` : translate('NO DATA');
    const windowPercent = (window, field, signed = false, digits = 2) => window?.mixed ? translate('NEUTRAL') : percent(window?.[field], signed, digits);
    const direction = metrics?.available ? metrics.direction : 'NEUTRAL';
    const color = direction === 'BACK' ? 'var(--text-success)' : direction === 'LAY' ? 'var(--text-danger)' : 'var(--text-brand-30-2)';
    const labels = {
        waiting: 'Monitoring starts 10 minutes before scheduled start.',
        collecting: 'Waiting for two fresh updates.',
        stale: 'Waiting for fresh provider updates.',
        stopped: 'Stopped at scheduled start',
        'final-five': 'Since monitoring began',
        monitoring: 'Since monitoring began',
    };
    const row = (label, value) => `<div class="flex justify-between gap-2"><span>${escape(translate(label))}</span><b>${escape(value)}</b></div>`;
    const backWidth = !metrics?.mixed && metrics?.back_percent != null ? Math.max(0, Math.min(100, Number(metrics.back_percent))) : 0;
    const layWidth = !metrics?.mixed && metrics?.lay_percent != null ? Math.max(0, Math.min(100, Number(metrics.lay_percent))) : 0;
    const trend = direction === 'BACK' ? 'BACK TREND' : direction === 'LAY' ? 'LAY TREND' : 'NEUTRAL';
    return `<div class="space-y-2 rounded-lg border border-[var(--border-control)] bg-[rgb(var(--surface))] p-2 text-xs" data-pressure-status="${status}">
        <div class="font-semibold">${escape(translate('Estimated Market Pressure'))}</div>
        <div class="text-[rgb(var(--text-muted))]">${escape(translate(labels[status]))}</div>
        ${status === 'final-five' ? `<div class="font-semibold text-[var(--text-amber-700)]">${escape(translate('Final 5 minutes'))}</div>` : ''}
        <div class="grid grid-cols-2 gap-2"><div><span class="font-semibold text-[var(--text-success)]">${escape(translate('Estimated BACK Activity'))}</span><b class="block text-sm">${escape(amount(metrics?.back_activity))}</b></div><div><span class="font-semibold text-[var(--text-danger)]">${escape(translate('Estimated LAY Activity'))}</span><b class="block text-sm">${escape(amount(metrics?.lay_activity))}</b></div></div>
        <div class="flex h-2 overflow-hidden rounded-full bg-[var(--border-control)]" aria-hidden="true"><div style="width:${backWidth}%;background:var(--text-success)"></div><div style="width:${layWidth}%;background:var(--text-danger)"></div></div>
        <div class="flex justify-between gap-2"><span>${escape(translate('BACK Percentage'))} ${escape(windowPercent(metrics, 'back_percent', false, 1))}</span><span>${escape(windowPercent(metrics, 'lay_percent', false, 1))} ${escape(translate('LAY Percentage'))}</span></div>
        <div class="border-t border-[var(--border-control)] pt-2"><div class="flex justify-between gap-2 font-bold" style="color:${color}"><span>${escape(translate('Net Market Pressure'))}</span><span class="text-sm">${escape(windowPercent(metrics, 'net', true))}</span></div><span class="font-semibold" style="color:${color}" aria-label="${escape(translate('Market Direction'))}">${escape(translate(trend))}</span></div>
        ${metrics?.mixed ? `<p class="text-[var(--text-amber-700)]">${escape(translate('Mixed signal: odds movement opposes estimated activity.'))}</p>` : ''}
        ${metrics?.available && metrics.net === null && !metrics.mixed ? `<p>${escape(translate('No price-supported liquidity reductions yet.'))}</p>` : ''}
        ${row('Liquidity added for BACK', amount(metrics?.back_added))}
        ${row('Liquidity added for LAY', amount(metrics?.lay_added))}
        ${['final-five', 'stopped'].includes(status) ? `<div class="border-t border-[var(--border-control)] pt-1"><b>${escape(translate('Final 5 minutes'))}</b>${row('Estimated BACK Activity', amount(summary?.last_five?.back_activity))}${row('Estimated LAY Activity', amount(summary?.last_five?.lay_activity))}${row('Net Market Pressure', windowPercent(summary?.last_five, 'net', true))}${row('Market Direction', summary?.last_five?.available ? summary.last_five.direction : 'NEUTRAL')}</div>` : ''}
        <p class="text-[rgb(var(--text-muted))]">${escape(translate('Estimated liquidity-based trend, not confirmed matched volume.'))}</p>
    </div>`;
}
