export function mountMarketVectorsGuide(document = globalThis.document, window = globalThis.window) {
    const modal = document.getElementById('modal');
    if (!modal || modal.dataset.viewerReady === '1') return null;
    modal.dataset.viewerReady = '1';
    const image = modal.querySelector('img');
    const closeButton = modal.querySelector('.x');
    const main = document.querySelector('main');
    let lastFocused = null;
    let previousInert = false;
    const pushEvent = data => { window.dataLayer = window.dataLayer || []; window.dataLayer.push(data); };
    const close = () => {
        if (!modal.classList.contains('open')) return;
        modal.classList.remove('open'); modal.setAttribute('aria-hidden', 'true');
        document.body.classList.remove('modal-open');
        main.inert = previousInert;
        image.removeAttribute('src');
        lastFocused?.focus();
    };
    const open = figure => {
        const source = new URL(figure.dataset.screenshot, window.location.origin);
        if (source.origin !== window.location.origin) return;
        lastFocused = document.activeElement;
        previousInert = main.inert;
        image.src = source.href;
        image.alt = figure.querySelector('img')?.alt ?? '';
        modal.classList.add('open'); modal.setAttribute('aria-hidden', 'false');
        document.body.classList.add('modal-open'); main.inert = true; closeButton.focus();
        pushEvent({ event: 'screenshot_view', screenshot: source.pathname, screen: figure.dataset.screen,
            analysis_date: figure.closest('.analysis-entry')?.id.replace('analysis-', '') });
    };
    document.addEventListener('click', event => {
        const figure = event.target.closest('[data-screenshot]');
        if (figure) open(figure);
        else if (event.target === modal || closeButton.contains(event.target)) close();
    });
    document.addEventListener('keydown', event => {
        if (modal.classList.contains('open')) {
            if (event.key === 'Escape') { event.preventDefault(); close(); }
            else if (event.key === 'Tab') { event.preventDefault(); closeButton.focus(); }
            return;
        }
        const figure = event.target.closest('[data-screenshot]');
        if (figure && ['Enter', ' '].includes(event.key)) { event.preventDefault(); open(figure); }
    });
    const revealHash = () => {
        let id;
        try { id = decodeURIComponent(window.location.hash.slice(1)); } catch { return; }
        const entry = document.getElementById(id);
        if (entry?.classList.contains('analysis-entry')) entry.open = true;
    };
    revealHash(); window.addEventListener('hashchange', revealHash);
    const fired = new Set();
    const measureScroll = () => {
        const root = document.documentElement;
        const percent = Math.min(100, Math.round((root.scrollTop + root.clientHeight) / Math.max(1, root.scrollHeight) * 100));
        for (const mark of [25, 50, 75, 100]) {
            if (percent >= mark && !fired.has(mark)) { fired.add(mark); pushEvent({ event: 'scroll_depth', percent: mark }); }
        }
    };
    window.addEventListener('scroll', measureScroll, { passive: true });
    measureScroll();
    return { open, close, measureScroll };
}

mountMarketVectorsGuide();
