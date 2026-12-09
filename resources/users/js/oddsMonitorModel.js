export const price = value => Number.isFinite(Number(value)) && Number(value) > 1 ? Number(value).toFixed(2) : '—';
export const sides = (market, sport = 'football') => ['match', 'first-match'].includes(market) ? (['football', 'icehockey', 'cricket'].includes(sport) ? ['home', 'draw', 'away'] : ['home', 'away']) : market === 'btts' ? ['yes', 'no'] : ['over', 'under'];
export const movement = quote => !quote || price(quote.from) === '—' || price(quote.current) === '—' || Number(quote.current) === Number(quote.from) ? 'same' : Number(quote.current) > Number(quote.from) ? 'up' : 'down';
export const history = quote => quote && movement(quote) !== 'same' ? `${price(quote.from)} → ${price(quote.current)}` : '';
export const newDrop = (previous, incoming) => Boolean(incoming?.revision && incoming.revision !== previous?.revision && Number(incoming.at) >= Number(previous?.at ?? 0));
export const isExpired = (match, serverNow) => Number(match.remove_at) <= serverNow;
export function leagueBlocks(matches) {
    let previous = null;
    let block = 0;
    return matches.map(match => {
        const header = match.league_key !== previous;
        if (header) block++;
        previous = match.league_key;
        return { match, header, headerKey: `${match.league_key}:${block}` };
    });
}

export function pinnacleHistory(quote, labels) {
    if (!quote) return '';
    const original = price(quote.initial ?? quote.from);
    const current = price(quote.current);
    const latest = price(quote.last_from ?? quote.from);
    if (original === '—' || current === '—' || Number(quote.last_from ?? quote.from) <= Number(quote.current)) return '';
    return `${labels.original}: ${original} → ${current}\n${labels.latestDrop}: ${latest} → ${current}`;
}
