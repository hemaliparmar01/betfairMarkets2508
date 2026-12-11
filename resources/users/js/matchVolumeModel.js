const numeric = value => value !== null && value !== '' && Number.isFinite(Number(value));
export const validOdds = value => numeric(value) && Number(value) > 1;
export const volumeBand = share => !numeric(share) ? '' : Number(share) >= 90 ? 'pct-red' : Number(share) >= 70 ? 'pct-orange' : Number(share) >= 50 ? 'pct-dark-yellow' : Number(share) >= 30 ? 'pct-light-yellow' : '';
export const concentrated = match => Object.values(match.cells ?? {}).some(cell => numeric(cell.matched_share) && Number(cell.matched_share) >= 90);
export function rankMatches(matches) {
    return [...matches].sort((a, b) => Number(concentrated(b)) - Number(concentrated(a))
        || (numeric(b.matched_total) ? Number(b.matched_total) : -1) - (numeric(a.matched_total) ? Number(a.matched_total) : -1)
        || Number(a.starts_at) - Number(b.starts_at) || String(a.id).localeCompare(String(b.id)));
}
export function quoteHistory(incoming, previous = null) {
    if (!validOdds(incoming?.current)) return null;
    const current = Number(incoming.current);
    const from = validOdds(incoming.previous) ? Number(incoming.previous)
        : validOdds(previous?.current) && Number(previous.current) !== current ? Number(previous.current)
            : previous?.previous ?? null;
    return { current, previous: validOdds(from) ? Number(from) : null };
}
export const quoteDirection = quote => !validOdds(quote?.previous) || !validOdds(quote?.current) || quote.current === quote.previous ? '' : quote.current > quote.previous ? 'up' : 'down';
