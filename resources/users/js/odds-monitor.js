import { price, sides, movement, history, newDrop, isExpired, leagueBlocks, pinnacleHistory, isPinnacleDrop } from './oddsMonitorModel.js';

const root = document.getElementById('oddsMonitor');
if (root) {
    const labels = JSON.parse(document.getElementById('oddsMonitorLabels').textContent);
    const body = root.querySelector('[data-table-body]');
    const head = root.querySelector('[data-table-head]');
    const badge = root.querySelector('[data-feed-state]');
    const summary = root.querySelector('[data-summary]');
    const tooltip = document.getElementById('oddsMonitorTooltip');
    const themeButton = root.querySelector('[data-theme-toggle]');
    let state = { day: 'today', market: 'match', sort: 'league', sport: 'football' };
    let payload = null;
    let request = null;
    let generation = 0;
    let scheduled = null;
    let pending = false;
    let removalTimer = null;
    let clockOffset = 0;
    let socketConnected = false;
    let stopped = false;
    let echo = null;
    let focusedTip = null;
    const rows = new Map();
    const headers = new Map();
    const element = (tag, className = '', text = '') => {
        const node = document.createElement(tag);
        node.className = className;
        node.textContent = text;
        return node;
    };
    const showPlaceholder = (message, loading = false) => {
        const row = element('tr');
        const cell = element('td', `empty-state${loading ? ' loading-state' : ''}`);
        cell.colSpan = sides(state.market, state.sport).length + 2;
        cell.setAttribute('role', 'status');
        if (loading) {
            const spinner = element('span', 'monitor-loader');
            spinner.setAttribute('aria-hidden', 'true');
            cell.append(spinner, element('span', 'sr-only', message));
        } else cell.textContent = message;
        row.append(cell); body.replaceChildren(row);
        body.closest('.table-wrapper').setAttribute('aria-busy', String(loading));
    };
    const theme = dark => {
        document.documentElement.dataset.theme = dark ? 'dark' : 'light';
        themeButton.textContent = dark ? '☀' : '☾';
        themeButton.setAttribute('aria-pressed', String(dark));
    };
    theme(document.documentElement.dataset.theme === 'dark');
    themeButton.addEventListener('click', () => {
        const dark = document.documentElement.dataset.theme !== 'dark';
        theme(dark);
        try { localStorage.setItem('bf-markets-theme', dark ? 'dark' : 'light'); } catch (_) { /* Storage may be disabled. */ }
    });
    root.querySelector('[data-back]').addEventListener('click', event => {
        if (document.referrer && new URL(document.referrer).origin === location.origin && window.history.length > 1) {
            event.preventDefault(); window.history.back();
        }
    });
    const hideTooltip = () => {
        focusedTip?.removeAttribute('aria-describedby');
        focusedTip = null;
        tooltip.hidden = true;
        tooltip.textContent = '';
    };
    const showTooltip = node => {
        if (!node?.dataset.history) return;
        hideTooltip();
        focusedTip = node;
        node.setAttribute('aria-describedby', tooltip.id);
        tooltip.textContent = node.dataset.history;
        tooltip.hidden = false;
        const rect = node.getBoundingClientRect();
        tooltip.style.left = `${Math.max(8, Math.min(innerWidth - tooltip.offsetWidth - 8, rect.left + rect.width / 2 - tooltip.offsetWidth / 2))}px`;
        tooltip.style.top = `${rect.top > tooltip.offsetHeight + 12 ? rect.top - tooltip.offsetHeight - 8 : rect.bottom + 8}px`;
    };
    root.addEventListener('pointerover', event => showTooltip(event.target.closest('[data-history]')));
    root.addEventListener('focusin', event => showTooltip(event.target.closest('[data-history]')));
    root.addEventListener('pointerout', event => { if (!focusedTip?.contains(event.relatedTarget)) hideTooltip(); });
    root.addEventListener('focusout', hideTooltip);
    window.addEventListener('scroll', hideTooltip, true);
    window.addEventListener('resize', hideTooltip);
    const status = () => { badge.textContent = payload?.feed?.state === 'live' && socketConnected ? labels.live : labels.delayed; };
    const createQuote = (provider) => {
        const node = element('div', provider === 'betfair' ? 'bf-row' : 'pin-row pin-empty');
        node.append(element('span', provider === 'betfair' ? 'label-bf' : 'label-pin', provider === 'betfair' ? 'Betfair' : 'Pinnacle'));
        const value = element('span', 'quote-value', '—');
        const arrow = element('span', 'arrow'); arrow.setAttribute('aria-hidden', 'true');
        const lay = provider === 'betfair' ? element('span', 'bf-lay') : null;
        node.append(value, arrow);
        if (lay) node.append(lay);
        return { node, value, arrow, lay, quote: null };
    };
    const paintQuote = (view, quote, pinnacle = false) => {
        if (pinnacle && price(quote?.current) === '—') quote = null;
        const text = price(quote?.current);
        if (view.value.textContent !== text) view.value.textContent = text;
        const direction = movement(pinnacle && quote ? { ...quote, from: quote.initial } : quote);
        const symbol = direction === 'up' ? '↑' : direction === 'down' ? '↓' : '';
        if (view.arrow.textContent !== symbol) view.arrow.textContent = symbol;
        const arrowClass = `arrow${symbol ? ` arrow-${direction}` : ''}`;
        if (view.arrow.className !== arrowClass) view.arrow.className = arrowClass;
        const tip = pinnacle && quote ? pinnacleHistory(quote, labels) : history(quote);
        if (tip) { view.node.dataset.history = tip; view.node.tabIndex = 0; }
        else { delete view.node.dataset.history; view.node.removeAttribute('tabindex'); }
        if (view.lay) view.lay.textContent = quote?.lay ? `${labels.lay} ${price(quote.lay)}` : '';
        if (pinnacle) {
            view.node.classList.toggle('pin-drop', isPinnacleDrop(quote));
            view.node.classList.toggle('pin-empty', !quote);
            if (!isPinnacleDrop(quote)) view.node.classList.remove('new-drop');
            if (isPinnacleDrop(quote) && newDrop(view.quote, quote)) {
                view.node.classList.remove('new-drop');
                void view.node.offsetWidth;
                view.node.classList.add('new-drop');
            }
        }
        view.quote = quote;
        if (focusedTip === view.node) showTooltip(view.node);
    };
    const matchedAmount = value => value !== null && value !== undefined && Number.isFinite(Number(value)) && Number(value) >= 0 ? '£' + Number(value).toLocaleString(undefined, { maximumFractionDigits: 2 }) : '—';
    const makeRow = match => {
        const node = element('tr'); node.dataset.eventId = match.id;
        const time = element('td', 'time-cell', match.time);
        const matchCell = element('td', 'match-cell');
        const name = element('span', 'match-name', `${match.home} - ${match.away}`); name.title = name.textContent;
        const matched = element('div', 'matched-volume'); matched.title = labels.exchangeCurrency;
        matchCell.append(name, matched); node.append(time, matchCell);
        const cells = {};
        for (const side of sides(state.market, state.sport)) {
            const td = element('td'); const block = element('div', 'odds-block');
            const betfair = createQuote('betfair'); const pinnacle = createQuote('pinnacle');
            const volume = element('div', 'matched-volume'); volume.title = labels.exchangeCurrency;
            td.append(volume);
            block.append(betfair.node, pinnacle.node); td.append(block); node.append(td);
            cells[side] = { betfair, pinnacle, volume };
        }
        return { node, time, name, cells, matched };
    };
    const render = () => {
        if (!payload) return;
        const now = (Date.now() + clockOffset) / 1000;
        payload.matches = payload.matches.filter(match => !isExpired(match, now));
        const ids = new Set(payload.matches.map(match => match.id));
        for (const [id, row] of rows) {
            if (!ids.has(id)) { row.node.remove(); rows.delete(id); hideTooltip(); }
        }
        const order = [];
        const wantedHeaders = new Set();
        for (const { match, header, headerKey } of leagueBlocks(payload.matches)) {
            if (header) {
                wantedHeaders.add(headerKey);
                let row = headers.get(headerKey);
                if (!row) { row = element('tr'); const title = element('th', 'league-header'); title.scope = 'rowgroup'; row.append(title); headers.set(headerKey, row); }
                row.firstChild.colSpan = sides(state.market, state.sport).length + 2;
                const title = `${match.country ? `${match.country}: ` : ''}${match.league}`;
                if (row.firstChild.textContent !== title) row.firstChild.textContent = title;
                order.push(row);
            }
            let row = rows.get(match.id);
            if (!row) { row = makeRow(match); rows.set(match.id, row); }
            if (row.time.textContent !== match.time) row.time.textContent = match.time;
            const name = `${match.home} - ${match.away}`;
            if (row.name.textContent !== name) { row.name.textContent = name; row.name.title = name; }
            row.matched.textContent = `${labels.matched ?? 'Matched'}: ${matchedAmount(match.matched_total)}`;
            for (const side of sides(state.market, state.sport)) {
                const cell = match.cells[side];
                row.cells[side].volume.textContent = `${labels.volume ?? 'Vol'}: ${matchedAmount(cell?.matched)}${cell?.matched_share == null ? '' : ` (${Number(cell.matched_share).toFixed(1)}%)`}`;
                paintQuote(row.cells[side].betfair, match.cells[side]?.betfair);
                paintQuote(row.cells[side].pinnacle, match.cells[side]?.pinnacle, true);
            }
            order.push(row.node);
        }
        for (const [key, row] of headers) if (!wantedHeaders.has(key)) { row.remove(); headers.delete(key); }
        body.querySelector('[data-empty]')?.remove();
        body.querySelector('.empty-state')?.closest('tr')?.remove();
        let cursor = body.firstChild;
        for (const node of order) {
            if (cursor === node) cursor = cursor.nextSibling;
            else body.insertBefore(node, cursor);
        }
        if (order.length === 0) {
            const row = element('tr'); row.dataset.empty = '';
            const td = element('td', 'empty-state', labels.empty); td.colSpan = sides(state.market, state.sport).length + 2;
            row.append(td); body.append(row);
        }
        summary.textContent = `${payload.date} · ${payload.timezone} · ${payload.matches.length} ${labels.count}`;
        clearTimeout(removalTimer);
        if (payload.matches.length) {
            const next = Math.min(...payload.matches.map(match => match.remove_at * 1000 - Date.now() - clockOffset));
            removalTimer = setTimeout(render, Math.max(1, Math.min(next + 5, 2147483647)));
        }
    };
    const columns = () => {
        const row = element('tr');
        const prefix = state.market.startsWith('first-') ? `${labels.firstHalf} · ` : '';
        const names = sides(state.market, state.sport).map(side => ({home:'1', draw:'X', away:'2', yes:labels.yes, no:labels.no, over:`${prefix}${labels.over} ${state.market.replace('first-', '')}`, under:`${prefix}${labels.under} ${state.market.replace('first-', '')}`})[side]);
        for (const label of [labels.time, labels.match, ...names]) { const th = element('th', '', label); th.scope = 'col'; row.append(th); }
        head.replaceChildren(row);
    };
    const marketLabel = market => {
        const first = market.startsWith('first-');
        const base = market.replace('first-', '');
        const label = base === 'match' ? (sides(market, state.sport).length === 2 ? labels.matchOddsTwoWay : labels.matchOdds) : base === 'btts' ? labels.btts : `${labels.total} ${base}`;
        return first ? `${labels.firstHalf} · ${label}` : label;
    };
    const marketTabs = markets => {
        const container = root.querySelector('[data-markets]');
        const key = JSON.stringify([state.sport, markets, state.market]);
        if (container.dataset.version === key) return;
        container.dataset.version = key;
        const title = element('span', 'filter-label', labels.markets);
        const totalLines = state.sport === 'basketball' ? markets.filter(market => Number.isFinite(Number(market)) && Number(market) > 0) : [];
        const buttons = markets.filter(market => !totalLines.includes(market)).map(market => {
            const button = element('button', `market-btn${state.market === market ? ' active' : ''}`, marketLabel(market));
            button.type = 'button'; button.dataset.market = market;
            button.setAttribute('aria-pressed', String(state.market === market));
            return button;
        });
        if (totalLines.length) {
            const select = element('select', `market-btn market-select${totalLines.includes(state.market) ? ' active' : ''}`);
            select.dataset.totalMarket = '';
            select.setAttribute('aria-label', labels.total);
            const placeholder = element('option', '', labels.total);
            placeholder.value = ''; placeholder.disabled = true;
            select.append(placeholder);
            for (const line of totalLines) {
                const option = element('option', '', marketLabel(line));
                option.value = line; select.append(option);
            }
            select.value = totalLines.includes(state.market) ? state.market : '';
            const matchIndex = buttons.findIndex(button => button.dataset.market === 'match');
            buttons.splice(matchIndex + 1, 0, select);
        }
        container.replaceChildren(title, ...buttons);
    };
    async function refresh() {
        if (stopped || document.hidden) return;
        if (request) { pending = true; return; }
        if (!payload) showPlaceholder(labels.loading, true);
        const version = generation;
        const active = new AbortController(); request = active;
        const url = new URL(root.dataset.source, location.origin);
        Object.entries(state).forEach(([key, value]) => url.searchParams.set(key, value));
        try {
            const response = await fetch(url, { headers: { Accept: 'application/json' }, credentials: 'same-origin', cache: 'no-store', signal: active.signal });
            if ([401,403].includes(response.status)) {
                stopped = true; payload = null; rows.clear(); headers.clear(); body.replaceChildren();
                showPlaceholder(labels.access);
                badge.textContent = labels.access; echo?.disconnect(); clearTimeout(removalTimer); hideTooltip(); return;
            }
            if (!response.ok) throw new Error('snapshot unavailable');
            const next = await response.json();
            if (version !== generation || active.signal.aborted) return;
            if (state.sport === 'basketball' && Number.isFinite(Number(state.market)) && !next.markets.includes(state.market)) {
                marketTabs(next.markets);
                const matchButton = [...root.querySelectorAll('[data-market]')].find(button => button.dataset.market === 'match');
                changeFilter('market', 'match', matchButton);
                return;
            }
            payload = next; clockOffset = next.server_time * 1000 - Date.now();
            root.querySelector('[data-timezone]').textContent = next.timezone;
            marketTabs(next.markets); render(); status();
        } catch (error) {
            if (error.name !== 'AbortError' && version === generation) { badge.textContent = labels.error; if (payload) render(); else showPlaceholder(labels.error); }
        } finally {
            if (request === active) {
                request = null;
                body.closest('.table-wrapper').setAttribute('aria-busy', 'false');
            }
            if (pending && !stopped) { pending = false; schedule(); }
        }
    }
    function schedule() {
        if (scheduled || document.hidden || stopped) return;
        scheduled = setTimeout(() => { scheduled = null; refresh(); }, 150);
    }
    const changeFilter = (kind, value, button = null) => {
        if (state[kind] === value) return;
        state[kind] = value; generation++;
        if (kind === 'sport') {
            state.market = 'match';
            marketTabs(state.sport === 'football' ? ['match','0.5','1.5','2.5','3.5','4.5','btts','first-match','first-0.5','first-1.5'] : ['match']);
        }
        request?.abort(); request = null; pending = false;
        clearTimeout(removalTimer); hideTooltip();
        root.querySelectorAll(`[data-${kind}]`).forEach(node => { const on = node === button; node.classList.toggle('active', on); node.setAttribute('aria-pressed', String(on)); });
        if (kind === 'market') {
            const select = root.querySelector('[data-total-market]');
            if (select) {
                select.value = [...select.children].some(option => option.value === value) ? value : '';
                select.classList.toggle('active', select.value !== '');
            }
        }
        if (kind !== 'sort') { payload = null; rows.clear(); headers.clear(); body.replaceChildren(); }
        columns(); refresh();
    };
    root.addEventListener('click', event => {
        const button = event.target.closest('[data-day],[data-sort],[data-market],[data-sport]');
        if (!button) return;
        const kind = button.hasAttribute('data-sport') ? 'sport' : button.hasAttribute('data-day') ? 'day' : button.hasAttribute('data-sort') ? 'sort' : 'market';
        changeFilter(kind, button.dataset[kind], button);
    });
    root.addEventListener('change', event => {
        const select = event.target.closest('[data-total-market]');
        if (select && select.value && [...select.children].some(option => option.value === select.value)) changeFilter('market', select.value);
    });
    let recovery = setInterval(refresh, 5000);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) { if (payload) render(); refresh(); } });
    if (import.meta.env.VITE_REVERB_APP_KEY) {
        import('./realtime.js').then(({ getRealtime }) => {
            getRealtime();
            if (stopped) return;
            echo = window.Echo;
            for (const sport of ['football','tennis','basketball','cricket','icehockey','americanfootball','baseball']) {
                echo.channel(`sports.${sport}.live`).listen('.score.updated', () => { if (state.sport === sport) schedule(); });
            }
            echo.channel('sports.pinnacle.drops').listen('.drops.updated', schedule);
            echo.connector.pusher.connection.bind('state_change', ({ current }) => {
                socketConnected = current === 'connected'; status(); if (socketConnected) schedule();
            });
            socketConnected = echo.connector.pusher.connection.state === 'connected'; status();
        }).catch(() => { socketConnected = false; status(); });
    }
    window.addEventListener('pagehide', () => { stopped = true; request?.abort(); clearInterval(recovery); clearTimeout(removalTimer); clearTimeout(scheduled); hideTooltip(); });
    window.addEventListener('pageshow', event => { if (event.persisted) { stopped = false; recovery = setInterval(refresh, 5000); refresh(); } });
    columns(); refresh();
}
