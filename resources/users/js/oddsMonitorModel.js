export const price = value => Number.isFinite(Number(value)) && Number(value) > 1 ? Number(value).toFixed(2) : '—';
export const sides = market => market === 'match' ? ['home', 'draw', 'away'] : market === 'btts' ? ['yes', 'no'] : ['over', 'under'];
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
