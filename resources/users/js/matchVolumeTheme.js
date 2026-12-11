const themeKey = 'bf-markets-theme';

export function mountMatchVolumeTheme(document = globalThis.document, window = globalThis.window) {
    const button = document.getElementById('themeToggle');
    const apply = dark => {
        document.documentElement.dataset.theme = dark ? 'dark' : 'light';
        document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
        document.body.classList.toggle('dark-mode', dark);
        if (button) {
            button.textContent = dark ? '☀️' : '🌙';
            button.setAttribute('aria-pressed', String(dark));
        }
    };
    const sync = () => {
        try { apply(window.localStorage.getItem(themeKey) === 'dark'); }
        catch { apply(document.documentElement.dataset.theme === 'dark'); }
    };
    sync();
    button?.addEventListener('click', () => {
        const dark = document.documentElement.dataset.theme !== 'dark';
        apply(dark);
        try { window.localStorage.setItem(themeKey, dark ? 'dark' : 'light'); } catch { /* Theme remains usable without storage. */ }
    });
    window.addEventListener('storage', event => {
        if (event.key === themeKey || event.key === null) sync();
    });
    window.addEventListener('pageshow', sync);
    document.addEventListener('visibilitychange', () => { if (!document.hidden) sync(); });
}
