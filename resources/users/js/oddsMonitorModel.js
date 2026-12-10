export const price = value => Number.isFinite(Number(value)) && Number(value) > 1 ? Number(value).toFixed(2) : '—';
export const sides = (market, sport = 'football') => ['match', 'first-match'].includes(market) ? (['football', 'icehockey', 'cricket'].includes(sport) ? ['home', 'draw', 'away'] : ['home', 'away']) : market === 'btts' ? ['yes', 'no'] : ['over', 'under'];
export const movement = quote => !quote || price(quote.from) === '—' || price(quote.current) === '—' || Number(quote.current) === Number(quote.from) ? 'same' : Number(quote.current) > Number(quote.from) ? 'up' : 'down';
export const history = quote => quote && price(quote.from) !== '—' && price(quote.current) !== '—' ? `${historyPrice(quote.from)} → ${historyPrice(quote.current)}` : '';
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

export const isPinnacleDrop = quote => Boolean(quote && Number.isFinite(Number(quote.last_from ?? quote.from)) && Number.isFinite(Number(quote.current)) && Number(quote.current) > 1 && Number(quote.last_from ?? quote.from) > Number(quote.current));

const historyPrice = value => {
    if (price(value) === '—') return '—';
    const [whole, fraction = ''] = Number(value).toFixed(8).split('.');
    return `${whole}.${fraction.replace(/0+$/, '').padEnd(2, '0')}`;
};

export function pinnacleHistory(quote, labels) {
    if (!quote || price(quote.initial) === '—' || price(quote.current) === '—') return '';
    return `${historyPrice(quote.initial)} → ${historyPrice(quote.current)}`;
}
