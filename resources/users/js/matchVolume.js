import { getRealtime } from './realtime.js';
import { mountMatchVolumeTheme } from './matchVolumeTheme.js';
import { rankMatches, quoteHistory, quoteDirection, volumeBand } from './matchVolumeModel.js';

const root = document.getElementById('matchVolume');
if (root) {
    const ka = root.dataset.locale === 'ka';
    const labels = ka ? { loading:'იტვირთება…', live:'ცოცხალი განახლებები', error:'განახლება დაგვიანებულია — ხელახლა ვცდილობთ', empty:'ამ თარიღისთვის მატჩები არ არის.', access:'საჭიროა აქტიური წვდომა.', match:'მატჩი', total:'მთლიანი ვოლუმი', prev:'წინა', now:'ახლა', over:'მეტი', under:'ნაკლები', yes:'კი', no:'არა', totalLabel:'ვოლუმი' }
        : { loading:'Loading…', live:'Live updates', error:'Updates delayed — retrying', empty:'No matches for this date.', access:'Active access required.', match:'Match', total:'Total Volume', prev:'Prev', now:'Now', over:'Over', under:'Under', yes:'Yes', no:'No', totalLabel:'Total' };
    const body = root.querySelector('#matches-container');
    const header = root.querySelector('[data-table-header]');
    const status = document.querySelector('[data-feed-state]');
    const marketRow = document.querySelector('[data-market]')?.parentElement;
    const marketNames = new Map([...document.querySelectorAll('[data-market]')].map(button => [button.dataset.market, button.textContent]));
    const state = { day:'today', sport:'football', market:'match' };
    const rows = new Map();
    let snapshot = null, request = null, revision = 0, stopped = false, interval = null, removalTimer = null, echo = null, channel = null, scheduled = null, offset = 0;
    const node = (tag, className = '', text = '') => { const el = document.createElement(tag); el.className = className; el.textContent = text; return el; };
    const money = value => value == null ? '—' : new Intl.NumberFormat(ka ? 'ka-GE' : 'en-GB', { style:'currency', currency:'GBP', maximumFractionDigits:2 }).format(value);
    function sideLabel(side) {
        return ({ home:'1', draw:'X', away:'2', over:labels.over, under:labels.under, yes:labels.yes, no:labels.no })[side] ?? side;
    }
    const placeholder = text => { body.replaceChildren(node('div', 'volume-status', text)); };
    function marketTabs(markets) {
        if (!marketRow) return;
        const label = marketRow.querySelector('.filter-label');
        const fragment = document.createDocumentFragment(); fragment.append(label);
        const totals = state.sport === 'basketball' ? markets.filter(value => /^\d+(?:\.\d+)?$/.test(value)) : [];
        for (const market of markets.filter(value => !totals.includes(value))) {
            const button = node('button', 'filter-btn'+(state.market === market ? ' active' : ''), marketNames.get(market) ?? `Over/Under ${market}`);
            button.type = 'button'; button.dataset.market = market; fragment.append(button);
        }
        if (totals.length) {
            const select = node('select', 'filter-btn'+(totals.includes(state.market) ? ' active' : '')); select.dataset.totalMarket = ''; select.setAttribute('aria-label', ka ? 'მეტი/ნაკლები' : 'Over/Under');
            const option = node('option', '', ka ? 'მეტი/ნაკლები' : 'Over/Under'); option.value = ''; select.append(option);
            for (const line of totals) { const option = node('option', '', `Over/Under ${line}`); option.value = line; select.append(option); }
            select.value = totals.includes(state.market) ? state.market : ''; fragment.append(select);
        }
        marketRow.replaceChildren(fragment);
    }
    function makeRow(match, sides) {
        const row = node('div','match-row'); row.dataset.matchId = match.id;
        const info = node('div','match-info'), league = node('div','match-league'), name = node('div','match-name'), time = node('div','match-time');
        info.append(league,name,time); row.append(info);
        const cells = new Map();
        for (const side of sides) {
            const cell = node('div','odds-box'); cell.dataset.label = sideLabel(side);
            const value = node('div','odds-value'), tip = node('span','tooltip-container'), odds = node('span'), arrow = node('span'), history = node('span','tooltip-text');
            tip.tabIndex = 0; tip.append(odds,arrow,history); value.append(tip);
            const badge = node('div','volume-badge'), percent = node('span','volume-pct'), amount = node('span','volume-amt'); badge.append(percent,amount); cell.append(value,badge); row.append(cell);
            cells.set(side,{ odds,arrow,history,tip,badge,percent,amount,quote:null });
        }
        const total = node('div','total-volume'), amount = node('strong'), label = node('span','',labels.totalLabel); total.append(amount,label); row.append(total);
        return { row,league,name,time,cells,amount,signature:sides.join('|') };
    }
    function render() {
        if (!snapshot) return;
        clearTimeout(removalTimer);
        const now = (Date.now()+offset)/1000;
        const matches = rankMatches(snapshot.matches.filter(match => Number(match.remove_at) > now));
        const sides = snapshot.sides;
        const grid = `minmax(0,2fr) repeat(${sides.length+1},minmax(0,1fr))`;
        header.style.setProperty('--volume-columns',grid);
        header.replaceChildren(...[labels.match,...sides.map(sideLabel),labels.total].map(text => node('div','',text)));
        const ids = new Set(matches.map(match => String(match.id)));
        for (const [id,view] of rows) if (!ids.has(id)) { view.row.remove(); rows.delete(id); }
        if (!matches.length) { placeholder(labels.empty); return; }
        body.querySelector('.volume-status')?.remove();
        for (const match of matches) {
            const id = String(match.id); let view = rows.get(id);
            if (!view || view.signature !== sides.join('|')) { view?.row.remove(); view = makeRow(match,sides); rows.set(id,view); }
            view.row.style.setProperty('--volume-columns',grid);
            view.league.textContent = [match.country,match.league].filter(Boolean).join(': ');
            view.name.textContent = `${match.home} — ${match.away}`; view.time.textContent = `${match.time} · ${snapshot.timezone}`; view.amount.textContent = money(match.matched_total);
            for (const side of sides) {
                const cell = match.cells[side] ?? {}, target = view.cells.get(side);
                target.quote = quoteHistory(cell.betfair,target.quote);
                const direction = quoteDirection(target.quote);
                target.odds.textContent = target.quote ? target.quote.current.toFixed(2) : '—';
                target.arrow.textContent = direction === 'up' ? ' ↑' : direction === 'down' ? ' ↓' : ''; target.arrow.className = direction === 'up' ? 'arrow-up' : direction === 'down' ? 'arrow-down' : '';
                const history = target.quote?.previous == null ? '' : `${labels.prev}: ${target.quote.previous.toFixed(2)} → ${labels.now}: ${target.quote.current.toFixed(2)}`;
                target.history.textContent = history; target.history.hidden = !history; target.tip.setAttribute('aria-label',history || target.odds.textContent);
                target.badge.className = 'volume-badge '+volumeBand(cell.matched_share);
                target.percent.textContent = cell.matched_share == null ? '—' : `${Number(cell.matched_share).toFixed(1)}%`;
                target.amount.textContent = money(cell.matched);
            }
            // Keep existing row nodes so live ranking does not discard tooltip/history state.
            body.append(view.row);
        }
        removalTimer = setTimeout(render,Math.min(2147483647,Math.max(1,Math.min(...matches.map(match => Number(match.remove_at)*1000-Date.now()-offset)))));
    }
    function connect() {
        echo = getRealtime();
        if (channel) echo?.leave(channel);
        channel = `sports.${state.sport}.live`;
        echo?.channel(channel).listen('.score.updated',schedule);
    }
    function schedule() {
        if (scheduled || stopped || document.hidden) return;
        scheduled = setTimeout(() => { scheduled = null; refresh(); },150);
    }
    async function refresh() {
        if (request || stopped || document.hidden) return;
        const current = new AbortController(), version = revision; request = current;
        const deadline = setTimeout(() => current.abort(),12000);
        const url = new URL(root.dataset.source,location.origin); Object.entries(state).forEach(([key,value]) => url.searchParams.set(key,value));
        body.setAttribute('aria-busy','true');
        try {
            const response = await fetch(url,{ headers:{ Accept:'application/json' },credentials:'same-origin',cache:'no-store',signal:current.signal });
            if (version !== revision) return;
            if ([401,403,419].includes(response.status)) { stopped = true; snapshot = null; rows.clear(); clearTimeout(removalTimer); placeholder(labels.access); status.textContent = labels.access; return; }
            if (!response.ok) throw new Error('Volume snapshot unavailable');
            const data = await response.json(); if (version !== revision || current.signal.aborted) return;
            snapshot = data; offset = Number(data.server_time)*1000-Date.now(); marketTabs(data.markets); render();
            status.textContent = data.feed?.state === 'live' ? labels.live : labels.error;
        } catch (error) { if (version === revision && !stopped) { status.textContent = labels.error; if (!snapshot) placeholder(labels.error); } }
        finally { clearTimeout(deadline); if (request === current) { request = null; body.setAttribute('aria-busy','false'); } }
    }
    function change(kind,value) {
        if (state[kind] === value) return;
        state[kind] = value; revision++; request?.abort(); request = null; snapshot = null; rows.clear(); clearTimeout(removalTimer); placeholder(labels.loading);
        if (kind === 'sport') { state.market = 'match'; connect(); marketTabs(['match']); }
        for (const button of document.querySelectorAll(`[data-${kind}]`)) button.classList.toggle('active',button.dataset[kind] === value);
        refresh();
    }
    document.addEventListener('click',event => { const button = event.target.closest('button[data-day],button[data-sport],button[data-market]'); if (!button) return; for (const kind of ['day','sport','market']) if (button.dataset[kind]) change(kind,button.dataset[kind]); });
    document.addEventListener('change',event => { if (event.target.matches('[data-total-market]') && event.target.value) change('market',event.target.value); });
    mountMatchVolumeTheme();
    interval = setInterval(refresh,5000);
    document.addEventListener('visibilitychange',() => { if (document.hidden) request?.abort(); else refresh(); });
    window.addEventListener('pagehide',() => { stopped = true; request?.abort(); clearInterval(interval); clearTimeout(removalTimer); clearTimeout(scheduled); scheduled = null; });
    window.addEventListener('pageshow',event => { if (event.persisted) { stopped = false; request = null; interval = setInterval(refresh,5000); refresh(); } });
    placeholder(labels.loading); connect(); refresh();
}
