<!DOCTYPE html>
<html lang="en" dir="ltr">
<head>
<meta charset="UTF-8">
<script>
(() => {
    let dark = false;
    try { dark = localStorage.getItem('bf-markets-theme') === 'dark'; } catch {}
    document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    document.documentElement.style.colorScheme = dark ? 'dark' : 'light';
})();
</script>

<meta name="csrf-token" content="{{ csrf_token() }}">
@if (\Illuminate\Support\Facades\Route::has('broadcasting.auth.batch'))
<meta name="broadcast-auth-batch-url" content="{{ route('broadcasting.auth.batch', absolute: false) }}">
@endif
<link rel="icon" href="{{ asset('favicon.png') }}">
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#f8f9fa">
<meta name="color-scheme" content="light dark">

<!-- ==================== SEO ==================== -->
<title>Match Volume Rating | Betfair Odds & Pinnacle Monitor</title>
<meta name="description" content="Betfair volume ranking. See the highest-volume matches and live odds movement (arrows) in real time.">
<meta name="keywords" content="Betfair volume, volume rating, football odds, sports betting monitoring, value betting">
<meta name="author" content="BF Markets Analytics">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="{{ route('volume-rating.en') }}">

<!-- Open Graph -->
<meta property="og:type" content="website">
<meta property="og:locale" content="en_US">
<meta property="og:site_name" content="BF Markets Analytics">
<meta property="og:title" content="Match Volume Rating | Betfair Odds Monitor">
<meta property="og:description" content="Highest-volume matches and live odds movement.">
<meta property="og:url" content="{{ route('volume-rating.en') }}">
<meta property="og:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- Twitter -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="Match Volume Rating | Betfair Odds Monitor">
<meta name="twitter:description" content="Highest-volume matches and live odds movement.">
<meta name="twitter:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- hreflang -->
<link rel="alternate" hreflang="ka" href="{{ route('volume-rating.ka') }}">
<link rel="alternate" hreflang="en" href="{{ route('volume-rating.en') }}">
<link rel="alternate" hreflang="x-default" href="{{ route('volume-rating.en') }}">

<!-- JSON-LD -->
<script type="application/ld+json">
{
  "@@context": "https://schema.org",
  "@type": "WebPage",
  "name": "Match Volume Rating",
  "description": "Betfair volume ranking and live odds monitoring.",
  "url": "{{ route('volume-rating.en') }}",
  "inLanguage": "en"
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
    --accent-green: #16a34a; /* Up arrow */
    --accent-red: #dc2626;   /* Down arrow */
    --highlight-bg: #fef3c7; 
    --highlight-text: #92400e;
    --row-hover: #f3f4f6;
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
    --highlight-bg: #422006;
    --highlight-text: #fcd34d;
    --row-hover: #334155;
  }

  /* ==================== RESET & BASE ==================== */
  * { box-sizing: border-box; margin: 0; padding: 0; }
  body {
    font-family: system-ui, -apple-system, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif;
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
    padding: 24px 20px;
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
  }
  .header-back:hover { color: var(--primary); }
  
  .header-actions { display: flex; gap: 12px; align-items: center; }

  .btn-theme {
    width: 36px;
    height: 36px;
    border-radius: 6px;
    border: 1px solid var(--border-color);
    display: flex;
    align-items: center;
    justify-content: center;
    color: var(--text-main);
    background: var(--bg-panel);
    font-size: 1.1rem;
  }

  .header-title {
    font-size: 1.6rem;
    font-weight: 700;
    color: var(--primary);
    margin: 16px 0 4px;
  }
  .header-live {
    display: inline-block;
    background: #fee2e2;
    color: #991b1b;
    padding: 2px 10px;
    border-radius: 12px;
    font-size: 0.75rem;
    font-weight: 600;
    margin-top: 8px;
  }
  [data-theme="dark"] .header-live { background: #7f1d1d; color: #fecaca; }

  /* ==================== FILTERS BAR ==================== */
  .filters-container {
    background: var(--bg-panel);
    border-bottom: 1px solid var(--border-color);
    padding: 16px 20px;
    display: flex;
    flex-direction: column;
    gap: 12px;
    align-items: center;
  }
  
  .filter-row {
    display: flex;
    flex-wrap: wrap;
    justify-content: center;
    gap: 8px;
    width: 100%;
    max-width: 1200px;
  }
  .filter-row.align-left {
    justify-content: flex-start;
  }

  .filter-label {
    font-weight: 600;
    font-size: 0.85rem;
    color: var(--text-main);
    align-self: center;
    margin-right: 8px;
  }

  .filter-btn {
    padding: 6px 14px;
    border-radius: 6px;
    font-size: 0.85rem;
    font-weight: 500;
    color: var(--text-main);
    border: 1px solid var(--border-color);
    background: var(--bg-panel);
    transition: all 0.2s;
  }
  .filter-btn:hover { border-color: var(--primary); }
  .filter-btn.active {
    background: var(--primary);
    color: #fff;
    border-color: var(--primary);
  }

  /* ==================== MAIN CONTAINER ==================== */
  .container {
    max-width: 1280px;
    margin: 20px auto;
    padding: 0 20px;
  }

  /* ==================== TABLE HEADER ==================== */
  .table-header {
    display: grid;
    grid-template-columns: var(--volume-columns, minmax(0,2fr) repeat(4,minmax(0,1fr)));
    background: var(--bg-panel);
    border: 1px solid var(--border-color);
    border-bottom: none;
    border-radius: 8px 8px 0 0;
    padding: 12px 16px;
    font-size: 0.75rem;
    font-weight: 700;
    color: var(--text-muted);
    text-transform: uppercase;
    letter-spacing: 0.5px;
    text-align: center;
  }
  .table-header > div:first-child { text-align: left; }

  /* ==================== MATCH ROW ==================== */
  .match-row {
    display: grid;
    grid-template-columns: var(--volume-columns, minmax(0,2fr) repeat(4,minmax(0,1fr)));
    background: var(--bg-panel);
    border: 1px solid var(--border-color);
    border-bottom: none;
    padding: 12px 16px;
    align-items: center;
    text-align: center;
    transition: background 0.2s;
  }
  .match-row:last-child {
    border-bottom: 1px solid var(--border-color);
    border-radius: 0 0 8px 8px;
  }
  .match-row:hover { background-color: var(--row-hover); }

  /* Match Info */
  .match-info {
    text-align: left;
    display: flex;
    flex-direction: column;
    gap: 4px;
  }
  .match-league {
    font-size: 0.75rem;
    color: var(--text-muted);
    display: flex;
    align-items: center;
    gap: 6px;
  }
  .match-league img { width: 16px; height: 11px; border-radius: 2px; object-fit: cover; }
  .match-name { font-size: 0.95rem; font-weight: 600; color: var(--text-main); }
  .match-time { font-size: 0.75rem; color: var(--text-muted); }

  /* Odds & Volume Box */
  .odds-box {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 4px;
    padding: 4px 0;
    position: relative;
  }
  
  .odds-value {
    font-size: 1rem;
    font-weight: 700;
    color: var(--text-main);
    display: flex;
    align-items: center;
    justify-content: center;
    gap: 4px;
  }

  /* Odds Arrows */
  .arrow-up { color: var(--accent-green); font-size: 0.85rem; }
  .arrow-down { color: var(--accent-red); font-size: 0.85rem; }
  
  /* Tooltip */
  .tooltip-container {
    position: relative;
    display: inline-flex;
    cursor: help;
  }
  .tooltip-text {
    visibility: hidden;
    width: max-content;
    background-color: #1f2937;
    color: #fff;
    text-align: center;
    border-radius: 4px;
    padding: 4px 8px;
    position: absolute;
    z-index: 10;
    bottom: 125%;
    left: 50%;
    transform: translateX(-50%);
    opacity: 0;
    transition: opacity 0.2s;
    font-size: 0.7rem;
    font-weight: 400;
    pointer-events: none;
  }
  .tooltip-text::after {
    content: "";
    position: absolute;
    top: 100%;
    left: 50%;
    margin-left: -5px;
    border-width: 5px;
    border-style: solid;
    border-color: #1f2937 transparent transparent transparent;
  }
  .tooltip-container:hover .tooltip-text { visibility: visible; opacity: 1; }

  /* Volume Badge */
  .volume-badge {
    display: flex;
    flex-direction: column;
    align-items: center;
    gap: 2px;
    padding: 4px 10px;
    border-radius: 4px;
    width: 100%;
    max-width: 110px;
    font-size: 0.8rem;
    background: #f1f5f9;
    color: #475569;
  }
  [data-theme="dark"] .volume-badge { background: #334155; color: #cbd5e1; }
  
  .volume-badge.high-volume {
    background: var(--highlight-bg);
    color: var(--highlight-text);
    font-weight: 700;
    border: 1px solid #fde047;
  }
  [data-theme="dark"] .volume-badge.high-volume { border-color: #854d0e; }

  .volume-pct { font-weight: 700; }
  .volume-amt { font-size: 0.7rem; opacity: 0.8; }

  /* Total Volume Column */
  .total-volume {
    font-size: 0.9rem;
    font-weight: 600;
    color: var(--text-main);
    display: flex;
    flex-direction: column;
    align-items: center;
  }
  .total-volume span { font-size: 0.7rem; color: var(--text-muted); font-weight: 400; }

  /* ==================== RESPONSIVE (MOBILE) ==================== */
  @media (max-width: 768px) {
    .table-header { display: none; }

    .match-row {
      grid-template-columns: 1fr;
      grid-template-rows: auto auto auto;
      gap: 12px;
      padding: 16px;
      margin-bottom: -1px;
    }

    .match-info { text-align: center; align-items: center; }

    .odds-box {
      flex-direction: row;
      justify-content: space-between;
      border-bottom: 1px dashed var(--border-color);
      padding-bottom: 8px;
    }
    .odds-box:last-child { border-bottom: none; padding-bottom: 0; }
    
    .odds-box::before {
      content: attr(data-label);
      font-weight: 600;
      font-size: 0.85rem;
      color: var(--text-muted);
    }

    .volume-badge {
      flex-direction: row;
      justify-content: space-between;
      max-width: none;
      width: auto;
      min-width: 120px;
    }
    
    .total-volume {
      flex-direction: row;
      justify-content: space-between;
      border-top: 1px solid var(--border-color);
      padding-top: 8px;
      margin-top: 4px;
    }
    
    .tooltip-text {
      bottom: auto;
      top: 125%; /* Tooltip below on mobile */
    }
    .tooltip-text::after {
      top: auto;
      bottom: 100%;
      border-color: transparent transparent #1f2937 transparent;
    }
  }
.volume-badge.pct-red{background:#fee2e2;color:#991b1b;border:1px solid #fca5a5}.volume-badge.pct-orange{background:#ffedd5;color:#9a3412}.volume-badge.pct-dark-yellow{background:#fde68a;color:#78350f}.volume-badge.pct-light-yellow{background:#fef9c3;color:#713f12}
[data-theme="dark"] .volume-badge.pct-red{background:#7f1d1d;color:#fecaca}[data-theme="dark"] .volume-badge.pct-orange{background:#7c2d12;color:#fed7aa}[data-theme="dark"] .volume-badge.pct-dark-yellow{background:#713f12;color:#fde68a}[data-theme="dark"] .volume-badge.pct-light-yellow{background:#422006;color:#fef9c3}
.tooltip-container:focus .tooltip-text{visibility:visible;opacity:1}.header-actions{display:flex;align-items:center;gap:8px}.volume-status{padding:24px;text-align:center;color:var(--text-muted)}.volume-timezone{font-size:12px;color:var(--text-muted);margin-left:8px}select.filter-btn{max-width:240px}
@media(prefers-reduced-motion:reduce){*{animation:none!important;transition:none!important}}
.match-info,.odds-box{min-width:0}.match-name{overflow-wrap:anywhere}.arrow-up,.arrow-down{display:inline-block;animation:volume-arrow .7s ease-in-out infinite alternate}@keyframes volume-arrow{to{transform:translateY(-2px)}}@media(prefers-reduced-motion:reduce){.arrow-up,.arrow-down{animation:none}}
</style>
</head>
<body>

<!-- GTM noscript -->
<noscript><iframe src="https://www.googletagmanager.com/ns.html?id=GTM-NHQJ3KC5" height="0" width="0" style="display:none;visibility:hidden"></iframe></noscript>

<!-- ==================== HEADER ==================== -->
<header class="header">
  <div class="header-top">
    <a href="{{ route('football.home') }}" class="header-back">← Back</a>
    <div class="header-actions"><a class="filter-btn" href="{{ route('volume-rating.en') }}" lang="en">EN</a><a class="filter-btn" href="{{ route('volume-rating.ka') }}" lang="ka">KA</a>
      <button class="btn-theme" id="themeToggle" aria-label="Toggle theme">🌙</button>
    </div>
  </div>
  <h1 class="header-title">Match Volume Rating</h1>
  <span class="header-live" data-feed-state role="status">Live updates</span>
</header>

<!-- ==================== FILTERS ==================== -->
<div class="filters-container">
  
  <!-- Date row -->
  <div class="filter-row align-left" style="max-width: 1200px; margin-bottom: 8px;">
    <div style="display: flex; gap: 8px; align-items: center;">
      <span class="filter-label">Date:</span>
      <button type="button" class="filter-btn active" data-day="today">Today</button>
      <button type="button" class="filter-btn" data-day="tomorrow">Tomorrow</button>
    </div>
  </div>

  <!-- Sports -->
  <div class="filter-row">
    <span class="filter-label">Sports:</span>
    <button type="button" class="filter-btn active" data-sport="football">Football</button>
    <button type="button" class="filter-btn" data-sport="tennis">Tennis</button>
    <button type="button" class="filter-btn" data-sport="basketball">Basketball</button>
    <button type="button" class="filter-btn" data-sport="cricket">Cricket</button>
    <button type="button" class="filter-btn" data-sport="icehockey">Ice Hockey</button>
    <button type="button" class="filter-btn" data-sport="americanfootball">American Football</button>
    <button type="button" class="filter-btn" data-sport="baseball">Baseball</button>
  </div>

  <!-- Markets -->
  <div class="filter-row">
    <span class="filter-label">Markets:</span>
    <button type="button" class="filter-btn active" data-market="match">Match Odds (1X2)</button>
    <button type="button" class="filter-btn" data-market="0.5">Over/Under 0.5</button>
    <button type="button" class="filter-btn" data-market="1.5">Over/Under 1.5</button>
    <button type="button" class="filter-btn" data-market="2.5">Over/Under 2.5</button>
    <button type="button" class="filter-btn" data-market="3.5">Over/Under 3.5</button>
    <button type="button" class="filter-btn" data-market="4.5">Over/Under 4.5</button>
    <button type="button" class="filter-btn" data-market="btts">BTTS (Yes/No)</button>
    <button type="button" class="filter-btn" data-market="first-match">First Half · Match Odds (1X2)</button>
    <button type="button" class="filter-btn" data-market="first-0.5">First Half · Over/Under 0.5</button>
    <button type="button" class="filter-btn" data-market="first-1.5">First Half · Over/Under 1.5</button>
  </div>
</div>

<!-- ==================== MAIN TABLE ==================== -->
<main class="container" id="matchVolume" data-source="{{ route('volume-rating.data') }}" data-locale="en">
  
  <div class="table-header" data-table-header>
    <div>Match</div>
    <div>1 (Home)</div>
    <div>X (Draw)</div>
    <div>2 (Away)</div>
    <div>Total Volume</div>
  </div>

  <div id="matches-container" aria-live="off" aria-busy="true">
    <!-- Rows injected via JS -->
  </div>

</main>


@vite('resources/users/js/matchVolume.js')
@include('users.partials.platform-alerts')
@include('users.partials.session-access-guard')
</body>
</html>