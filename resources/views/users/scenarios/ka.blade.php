<!DOCTYPE html>
<html lang="ka" dir="ltr">
<head>
<link rel="icon" href="{{ asset('favicon.png') }}">
<script>(()=>{try{document.documentElement.dataset.theme=localStorage.getItem('bf-markets-theme')==='dark'?'dark':'light';}catch{}})();</script>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#f8f9fa">
<meta name="color-scheme" content="light dark">

<!-- ==================== SEO ==================== -->
<title>მატჩების სცენარები | BF Markets</title>
<meta name="description" content="BF Markets-ის ანალიტიკური ხედვები. ფეხბურთის, ჩოგბურთის, კალათბურთის, ჰოკეისა და კრიკეტის სცენარები. ნახეთ ბაზრის ვოლუმის ანალიზი (Betfair & Pinnacle) და A-F სისტემის სცენარები.">
<meta name="keywords" content="BF Markets, A-F system, market scenarios, Betfair volume, Pinnacle odds">
<meta name="author" content="BF Markets Analytics">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="{{ route('scenarios.ka') }}">

<!-- Open Graph -->
<meta property="og:type" content="website">
<meta property="og:locale" content="ka_GE">
<meta property="og:site_name" content="BF Markets Analytics">
<meta property="og:title" content="ბაზრის სცენარები | BF Markets">
<meta property="og:description" content="BF Markets-ის ანალიტიკური ხედვები. სცენარები და ბაზრის ანალიზი.">
<meta property="og:url" content="{{ route('scenarios.ka') }}">
<meta property="og:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- Twitter -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="ბაზრის სცენარები | BF Markets">
<meta name="twitter:description" content="BF Markets-ის ანალიტიკური ხედვები. სცენარები და ბაზრის ანალიზი.">
<meta name="twitter:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- hreflang -->
<link rel="alternate" hreflang="ka" href="{{ route('scenarios.ka') }}">
<link rel="alternate" hreflang="en" href="{{ route('scenarios.en') }}">
<link rel="alternate" hreflang="x-default" href="{{ route('scenarios.en') }}">

<!-- JSON-LD -->
<script type="application/ld+json">
{
  "@@context": "https://schema.org",
  "@type": "WebPage",
  "name": "ბაზრის სცენარები",
  "description": "BF Markets-ის ანალიტიკური ხედვები.",
  "url": "{{ route('scenarios.ka') }}",
  "inLanguage": "ka"
}
</script>

<!-- GTM / GA4 -->
<script>(function(w,d,s,l,i){w[l]=w[l]||[];w[l].push({'gtm.start':
new Date().getTime(),event:'gtm.js'});var f=d.getElementsByTagName(s)[0],
j=d.createElement(s),dl=l!='dataLayer'?'&l='+l:'';j.async=true;j.src=
'https://www.googletagmanager.com/gtm.js?id='+i+dl;f.parentNode.insertBefore(j,f);
})(window,document,'script','dataLayer','GTM-NHQJ3KC5');</script>

<style>
  /* ==================== CSS VARIABLES (LIGHT/DARK) ==================== */
  :root {
    --bg-page: #f8f9fa;
    --bg-panel: #ffffff;
    --bg-header: #ffffff;
    --border-color: #e5e7eb;
    --text-main: #1f2937;
    --text-muted: #6b7280;
    --primary: #1e3a5f; 
    --primary-hover: #2a4d7a;
    --accent-green: #16a34a;
    --accent-red: #dc2626;
    --accent-yellow: #d97706;
    --accent-blue: #2563eb;
    --bg-badge-green: #dcfce7;
    --bg-badge-red: #fee2e2;
    --bg-badge-yellow: #fef3c7;
    --bg-badge-blue: #dbeafe;
  }

  [data-theme="dark"] {
    --bg-page: #0f172a;
    --bg-panel: #1e293b;
    --bg-header: #1e293b;
    --border-color: #334155;
    --text-main: #f8fafc;
    --text-muted: #94a3b8;
    --primary: #3b82f6;
    --primary-hover: #2563eb;
    --accent-green: #4ade80;
    --accent-red: #f87171;
    --accent-yellow: #fbbf24;
    --accent-blue: #60a5fa;
    --bg-badge-green: rgba(74,222,128,0.15);
    --bg-badge-red: rgba(248,113,113,0.15);
    --bg-badge-yellow: rgba(251,191,36,0.15);
    --bg-badge-blue: rgba(96,165,250,0.15);
  }

  /* ==================== RESET & BASE ==================== */
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: 'Noto Sans Georgian', system-ui, -apple-system, sans-serif;
    background-color: var(--bg-page);
    color: var(--text-main);
    line-height: 1.5;
    -webkit-font-smoothing: antialiased;
    transition: background-color 0.3s, color 0.3s;
  }

  a { text-decoration: none; color: inherit; }
  button { font-family: inherit; cursor: pointer; border: none; background: none; }

  /* ==================== HEADER ==================== */
  .header {
    background: var(--bg-header);
    border-bottom: 1px solid var(--border-color);
    padding: 20px;
    text-align: center;
    position: relative;
  }
  .header-top {
    display: flex;
    justify-content: space-between;
    align-items: center;
    max-width: 1200px;
    margin: 0 auto;
  }
  .header-back {
    font-size: 0.9rem;
    color: var(--text-muted);
    display: flex;
    align-items: center;
    gap: 6px;
    transition: color 0.2s;
    background: none;
    border: none;
    padding: 0;
  }
  .header-back:hover { color: var(--primary); }
  
  .header-actions { display: flex; gap: 10px; align-items: center; }

  .btn-lang {
    background: var(--bg-panel);
    border: 1px solid var(--border-color);
    color: var(--text-main);
    padding: 6px 10px;
    border-radius: 6px;
    font-size: 0.75rem;
    font-weight: 700;
  }
  .btn-lang.active { background: var(--primary); color: white; border-color: var(--primary); }

  .btn-theme {
    width: 32px;
    height: 32px;
    border-radius: 6px;
    border: 1px solid var(--border-color);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--text-main);
    background: var(--bg-panel);
    font-size: 1rem;
  }

  .btn-archive {
    background: var(--bg-panel);
    border: 1px solid var(--border-color);
    color: var(--text-main);
    padding: 6px 14px;
    border-radius: 6px;
    font-size: 0.85rem;
    font-weight: 600;
    display: flex;
    align-items: center;
    gap: 6px;
    transition: all 0.2s;
  }
  .btn-archive:hover { background: var(--primary); color: white; border-color: var(--primary); }

  .header-title {
    font-size: 1.6rem;
    font-weight: 700;
    color: var(--primary);
    margin: 16px 0 4px;
  }
  .header-subtitle {
    font-size: 0.9rem;
    color: var(--text-muted);
    margin-bottom: 8px;
  }
  .header-live {
    display: inline-block;
    background: #fee2e2;
    color: #991b1b;
    padding: 2px 10px;
    border-radius: 12px;
    font-size: 0.75rem;
    font-weight: 600;
  }
  [data-theme="dark"] .header-live { background: #7f1d1d; color: #fecaca; }

  /* ==================== MAIN CONTAINER ==================== */
  .container {
    max-width: 1200px;
    margin: 20px auto;
    padding: 0 20px;
  }

  /* ==================== SECTIONS ==================== */
  .section-title {
    font-size: 1.1rem;
    font-weight: 700;
    color: var(--text-main);
    margin: 30px 0 16px;
    display: flex;
    align-items: center;
    gap: 8px;
  }
  .section-title::before {
    content: '';
    display: block;
    width: 4px;
    height: 20px;
    background: var(--primary);
    border-radius: 2px;
  }

  /* ==================== MATCH CARD ==================== */
  .match-card {
    background: var(--bg-panel);
    border: 1px solid var(--border-color);
    border-radius: 8px;
    padding: 16px 20px;
    margin-bottom: 16px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    position: relative;
    transition: transform 0.2s, box-shadow 0.2s;
  }
  .match-card:hover { transform: translateY(-2px); box-shadow: 0 4px 12px rgba(0,0,0,0.05); }
  
  .match-card.lvl-a { border-left: 4px solid var(--accent-green); }
  .match-card.lvl-b { border-left: 4px solid var(--accent-green); }
  .match-card.lvl-c { border-left: 4px solid var(--accent-yellow); }
  .match-card.lvl-d, .match-card.lvl-d1, .match-card.lvl-d2, .match-card.lvl-d3 { border-left: 4px solid var(--accent-red); }
  .match-card.lvl-e, .match-card.lvl-f { border-left: 4px solid #f59e0b; }
  
  .match-card.final-verdict {
    background: rgba(22, 163, 74, 0.03);
  }
  
  .match-card.archived {
    opacity: 0.6;
    filter: grayscale(30%);
    border-left-color: var(--border-color);
  }

  .card-header {
    display: flex;
    justify-content: space-between;
    align-items: flex-start;
    flex-wrap: wrap;
    gap: 10px;
  }
  .match-info { display: flex; flex-direction: column; gap: 4px; }
  
  .match-league { 
    font-size: 0.75rem; 
    color: var(--text-muted); 
    display: flex; 
    align-items: center; 
    gap: 6px; 
    font-weight: 600;
  }
  .match-league span { display: flex; align-items: center; gap: 4px; background: var(--bg-page); padding: 2px 8px; border-radius: 4px; }

  .match-name { font-size: 1.05rem; font-weight: 700; color: var(--text-main); }
  .match-time { font-size: 0.8rem; color: var(--text-muted); }

  .card-status {
    display: flex;
    align-items: center;
    gap: 8px;
  }
  
  .badge {
    padding: 4px 10px;
    border-radius: 20px;
    font-size: 0.75rem;
    font-weight: 700;
    display: inline-flex;
    align-items: center;
    gap: 4px;
  }
  .badge-level-a { background: var(--bg-badge-green); color: var(--accent-green); }
  .badge-level-b { background: var(--bg-badge-green); color: var(--accent-green); }
  .badge-level-c { background: var(--bg-badge-yellow); color: var(--accent-yellow); }
  .badge-level-d, .badge-level-d1, .badge-level-d2, .badge-level-d3 { background: var(--bg-badge-red); color: var(--accent-red); }
  .badge-level-e, .badge-level-f { background: #ffedd5; color: #c2410c; }
  .badge-level-n { background: #f3f4f6; color: #4b5563; }
  [data-theme="dark"] .badge-level-e, [data-theme="dark"] .badge-level-f { background: rgba(194,65,12,0.2); color: #fdba74; }

  @keyframes pulse {
    0% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0.7); }
    70% { transform: scale(1); box-shadow: 0 0 0 6px rgba(220, 38, 38, 0); }
    100% { transform: scale(0.95); box-shadow: 0 0 0 0 rgba(220, 38, 38, 0); }
  }
  .badge-new {
    background: var(--accent-red);
    color: white;
    animation: pulse 2s infinite;
    font-size: 0.65rem;
    text-transform: uppercase;
    letter-spacing: 0.5px;
  }

  .card-body {
    display: grid;
    grid-template-columns: 1fr 1fr;
    gap: 16px;
    background: var(--bg-page);
    padding: 12px;
    border-radius: 6px;
    font-size: 0.9rem;
  }
  .scenario-block { display: flex; flex-direction: column; gap: 4px; }
  .scenario-label { font-size: 0.75rem; color: var(--text-muted); font-weight: 600; text-transform: uppercase; }
  .scenario-value { font-weight: 700; color: var(--text-main); }
  
  .card-footer {
    display: flex;
    flex-direction: column;
    gap: 8px;
    font-size: 0.85rem;
    color: var(--text-muted);
    border-top: 1px dashed var(--border-color);
    padding-top: 12px;
  }
  .reasons-list { margin: 0; padding-left: 20px; }
  .reasons-list li { margin-bottom: 4px; }
  .risk-text { color: var(--accent-red); font-weight: 600; display: flex; align-items: center; gap: 4px; }

  /* ==================== ARCHIVE VIEW ==================== */
  .archive-view { display: none; }
  .archive-view.active { display: block; }
  .main-view { display: block; }
  .main-view.hidden { display: none; }

  /* ==================== MOBILE ==================== */
  @media (max-width: 768px) {
    .card-body { grid-template-columns: 1fr; gap: 10px; }
    .header-top { flex-direction: row; flex-wrap: wrap; gap: 10px; }
    .header-back { margin-bottom: 10px; width: 100%; }
    .header-actions { width: 100%; justify-content: space-between; }
    .header-title { font-size: 1.4rem; margin-top: 10px; }
  }

  /* ==================== FOOTER ==================== */
  .page-footer {
    background: var(--bg-panel);
    border-top: 1px solid var(--border-color);
    padding: 40px 20px 30px;
    margin-top: 50px;
    color: var(--text-muted);
    font-size: 0.85rem;
  }
  
  .footer-disclaimer {
    max-width: 800px;
    margin: 0 auto 20px;
    text-align: center;
    line-height: 1.6;
  }
  
  .footer-text {
    margin-bottom: 12px;
  }
  
  .footer-text strong {
    color: var(--text-main);
  }
  
  .footer-meta {
    text-align: center;
    font-size: 0.75rem;
    color: var(--text-muted);
    border-top: 1px dashed var(--border-color);
    padding-top: 20px;
    max-width: 800px;
    margin: 0 auto;
  }
.match-name,.match-league,.reasons-list li,.risk-text,.scenario-value{overflow-wrap:anywhere;white-space:normal;min-width:0}
.match-info{min-width:0}.header-actions{flex-wrap:wrap}.btn-lang,.btn-archive{text-decoration:none}
.badge-new{display:inline-block;animation:scenario-pulse 1.4s ease-in-out infinite}.badge-new[hidden]{display:none}.badge-new.is-quiet{animation:none}
@keyframes scenario-pulse{50%{opacity:.4}}@media(prefers-reduced-motion:reduce){.badge-new{animation:none}}
.status-bar,.data-gap{font-size:13px;line-height:1.5;margin-top:12px}

.system-info{position:relative;z-index:5}.system-info summary{display:flex;align-items:center;justify-content:center;width:38px;height:38px;border:1px solid var(--border-color);border-radius:50%;background:var(--bg-panel);color:var(--text-main);font-weight:700;cursor:pointer;list-style:none}
.system-info summary::-webkit-details-marker{display:none}.system-info summary:focus-visible{outline:2px solid var(--primary);outline-offset:3px}
.system-info-body{display:none;position:absolute;right:0;top:100%;width:min(340px,calc(100vw - 48px));padding:16px;background:var(--bg-panel);color:var(--text-main);border:1px solid var(--border-color);border-radius:12px;box-shadow:0 8px 24px rgba(0,0,0,.15);line-height:1.6;font-size:14px;white-space:normal}
.system-info[open] .system-info-body{display:block}
@media(max-width:480px){.system-info-body{right:auto;left:0}}

.scenario-monitoring{padding:24px;white-space:normal}.scenario-monitoring-heading{display:flex;align-items:center;gap:10px;color:var(--text-main);font-weight:600;margin-bottom:10px}.scenario-monitoring p{line-height:1.6;color:var(--text-muted)}
.scenario-monitoring-dot{width:9px;height:9px;flex:0 0 9px;border-radius:50%;background:var(--accent-blue);animation:scenario-monitor-pulse 2.4s ease-in-out infinite}.scenario-monitoring-checked{font-size:12px;margin-top:12px}
@keyframes scenario-monitor-pulse{0%,100%{opacity:.45;box-shadow:0 0 0 0 transparent}50%{opacity:1;box-shadow:0 0 0 5px var(--bg-badge-blue)}}
@media(prefers-reduced-motion:reduce){.scenario-monitoring-dot{animation:none}}

/* Scenario card hierarchy and risk emphasis. */
.match-card .card-header{display:grid;grid-template-columns:minmax(0,1fr) auto;align-items:start}
.match-card .card-status{grid-column:1/-1;flex-wrap:wrap}
.match-card .match-time{text-align:right;white-space:normal;max-width:180px}
.match-card .reasons-heading{font-size:.85rem;color:var(--text-main);font-weight:700;margin:4px 0 0}
@media(max-width:480px){.match-card .card-header{grid-template-columns:1fr}.match-card .match-time{text-align:left;max-width:none}}

.match-card .card-body{grid-template-columns:1fr;gap:12px}
.match-card .scenario-main-value{font-size:1.35rem;font-weight:800;line-height:1.4}
.match-card .scenario-alternative .scenario-value{font-size:1rem;font-weight:500}
.match-card .risk-text{padding:12px 14px;border:1px solid #f2b58b;border-left:4px solid #d96a16;border-radius:8px;background:#fff4e8;color:#843c0c;line-height:1.6}
.match-card .status-bar{margin-top:16px;padding-top:12px;border-top:1px solid var(--border,#dce3eb)}
[data-theme="dark"] .match-card .risk-text{background:#35251b;color:#ffd5ab;border-color:#a96632}
</style>
</head>
<body>

<!-- GTM noscript -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-NHQJ3KC5" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>

<!-- ==================== HEADER ==================== -->
<header class="header">
  <div class="header-top">
    <a href="{{ route('home') }}" class="header-back">← უკან</a>
    
    <div class="header-actions">
      @include('users.scenarios.system-info')
      <a class="btn-archive" id="btnArchiveToggle" href="{{ route('scenarios.ka', ['archive' => $archive ? 0 : 1]) }}">{{ $archive ? '← მიმდინარე' : '📁 არქივი' }}</a>
      <a class="btn-lang active" href="{{ route('scenarios.ka', ['archive' => $archive ? 1 : 0]) }}">KA</a>
      <a class="btn-lang" href="{{ route('scenarios.en', ['archive' => $archive ? 1 : 0]) }}">EN</a>
      <button class="btn-theme" id="themeToggle" aria-label="თემის შეცვლა">🌙</button>
    </div>
  </div>
  <h1 class="header-title" id="pageTitle">{{ $archive ? 'მატჩების სცენარების არქივი' : 'BF Markets-ის ხედვები მატჩების სცენარებზე' }}</h1>
  <p class="header-subtitle" id="pageSubtitle">BF Markets-ის ანალიტიკური ხედვები</p>
  <span class="header-live" id="liveBadge">ცოცხალი განახლებები</span>
</header>

<!-- ==================== MAIN CONTENT ==================== -->
<main class="container">
  
  <div id="scenarioCards" aria-live="polite" data-url="{{ request()->fullUrl() }}">@include('users.scenarios.cards')</div>

</main>

<!-- ==================== FOOTER ==================== -->
<footer class="page-footer">
  <div class="footer-disclaimer">
    <p class="footer-text">
      ეს არის <strong>BF Markets-ის ანალიტიკური ხედვები</strong>. ჩვენ ვაანალიზებთ ბაზრის ვოლუმსა და კოეფიციენტების დინამიკას (Betfair & Pinnacle) და ვატარებთ მათ ჩვენი შიდა <strong>A-F სისტემის პრიზმაში</strong>.
    </p>
    <p class="footer-text">
      ჩვენ განგებ არ ვარქმევთ ამას პროგნოზებს, რადგან არა ვართ ტიპსტერები და არ გვაქვს პრეტენზია გარანტირებულ შედეგებზე. 
      ჩვენ ვაანალიზებთ სპორტული ბირჟის ბაზრებს, პინაკლის კოეფიციენტების დინამიკას და ჩვენი A-F სისტემით ვახდენთ <strong>დაახლოებითი სცენარების გამოკვეთას</strong>, თუ საით შეიძლება წავიდეს თამაშის სცენარები.
    </p>
  </div>
  <div class="footer-meta">
    <p>ℹ️ ანალიზები ინახება 5 დღის განმავლობაში. © 2026 BF Markets Analytics.</p>
  </div>
</footer>

<script>
(() => {
 const root = document.documentElement;
 const toggle = document.getElementById('themeToggle');
 const applyTheme = () => { let value = 'light'; try { value = localStorage.getItem('bf-markets-theme') || 'light'; } catch {} root.dataset.theme = value === 'dark' ? 'dark' : 'light'; toggle.textContent = value === 'dark' ? '☀️' : '🌙'; };
 applyTheme();
 toggle.addEventListener('click', () => { try { localStorage.setItem('bf-markets-theme', root.dataset.theme === 'dark' ? 'light' : 'dark'); } catch {} applyTheme(); });
 window.addEventListener('storage', applyTheme);
 const cards = document.getElementById('scenarioCards');
 const seen = new Map();
 let active = true;
 let priorityTimer;
 const sortCards = () => {
  const nodes = Array.from(cards.querySelectorAll('.match-card[data-scenario-id]'));
  const rank = card => {
   if (card.dataset.archived === '1' || (Number(card.dataset.kickoff) > 0 && Number(card.dataset.kickoff) <= Date.now())) return 3;
   const badge = card.querySelector('[data-new]');
   if (badge && !badge.hidden) return 0;
   return card.dataset.stage === 'preliminary' ? 1 : 2;
  };
  const original = nodes.slice();
  nodes.sort((a,b) => rank(a)-rank(b) || (rank(a) === 3 ? -1 : 1) * (Number(a.dataset.kickoff || 0)-Number(b.dataset.kickoff || 0)));
  if (nodes.some((card,index) => card !== original[index])) for (const card of nodes.reverse()) cards.prepend(card);
 };
 const markNew = () => {
  clearTimeout(priorityTimer);
  if (!active) return;
  for (const card of cards.querySelectorAll('[data-final="1"]')) {
   if (!seen.has(card.dataset.scenarioId)) seen.set(card.dataset.scenarioId, Date.now());
   const age = Date.now() - seen.get(card.dataset.scenarioId);
   const until = Number(card.dataset.kickoff) || seen.get(card.dataset.scenarioId)+30000;
   const badge = card.querySelector('[data-new]');
   badge.hidden = until <= Date.now();
   badge.classList?.toggle('is-quiet', age >= 30000);
  }
  sortCards();
  priorityTimer = setTimeout(markNew,1000);
 };
 markNew();
 let timer;
 let request;
 const poll = async () => {
  if (!active) return;
  if (!document.hidden) {
   request = new AbortController();
   const timeout = setTimeout(() => request.abort(), 10000);
   try { const response = await fetch(cards.dataset.url, {headers:{Accept:'application/json'},cache:'no-store',signal:request.signal});
    if (response.status === 401 || response.status === 403) { window.location.reload(); return; }
    if (!response.ok) throw new Error('request failed');
    const payload = await response.json(); if (active) { cards.innerHTML = payload.html; markNew(); }
   } catch { const notice = cards.querySelector?.('.scenario-monitoring-checked'); if (notice) notice.textContent = 'კავშირი შეფერხებულია. ხელახლა მოწმდება…'; } finally { clearTimeout(timeout); request = null; }
  }
  if (active) timer = setTimeout(poll, 15000);
 };
 timer = setTimeout(poll, 15000);
 window.addEventListener('pagehide', () => { active=false; clearTimeout(timer); clearTimeout(priorityTimer); request?.abort(); });
 window.addEventListener('pageshow', event => { if(event.persisted) { active=true; markNew(); poll(); } });
})();
</script>
@include('users.partials.platform-alerts')
@include('users.partials.session-access-guard')
</body>
</html>
