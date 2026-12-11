<!DOCTYPE html>
<html lang="ka" dir="ltr">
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
<title>მატჩების ვოლუმ-რეიტინგი | Betfair კოეფიციენტები</title>
<meta name="description" content="Betfair-ის ვოლუმის რეიტინგი. ნახეთ ყველაზე დიდი მოცულობის მატჩები და კოეფიციენტების მოძრაობა (ისრები) რეალურ დროში.">
<meta name="keywords" content="Betfair volume, ვოლუმის რეიტინგი, football odds, ფეხბურთის კოეფიციენტები, მონიტორინგი">
<meta name="author" content="BF Markets Analytics">
<meta name="robots" content="index, follow, max-image-preview:large">
<link rel="canonical" href="{{ route('volume-rating.ka') }}">

<!-- Open Graph -->
<meta property="og:type" content="website">
<meta property="og:locale" content="ka_GE">
<meta property="og:site_name" content="BF Markets Analytics">
<meta property="og:title" content="მატჩების ვოლუმ-რეიტინგი | Betfair მონიტორინგი">
<meta property="og:description" content="ყველაზე დიდი ვოლუმის მატჩები და კოეფიციენტების მოძრაობა.">
<meta property="og:url" content="{{ route('volume-rating.ka') }}">
<meta property="og:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- Twitter -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="მატჩების ვოლუმ-რეიტინგი | Betfair მონიტორინგი">
<meta name="twitter:description" content="ყველაზე დიდი ვოლუმის მატჩები და კოეფიციენტები.">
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
  "name": "მატჩების ვოლუმ-რეიტინგი",
  "description": "Betfair-ის ვოლუმის რეიტინგი და კოეფიციენტების მონიტორინგი.",
  "url": "{{ route('volume-rating.ka') }}",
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
    --accent-green: #16a34a; /* მწვანე ისარი */
    --accent-red: #dc2626;   /* წითელი ისარი */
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
      top: 125%; /* მობილურზე ტულტიპი ქვემოთ გამოჩნდეს */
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
    <a href="{{ route('football.home') }}" class="header-back">← უკან</a>
    <div class="header-actions"><a class="filter-btn" href="{{ route('volume-rating.en') }}" lang="en">EN</a><a class="filter-btn" href="{{ route('volume-rating.ka') }}" lang="ka">KA</a>
      <button class="btn-theme" id="themeToggle" aria-label="თემის შეცვლა">🌙</button>
    </div>
  </div>
  <h1 class="header-title">მატჩების ვოლუმ-რეიტინგი</h1>
  <span class="header-live" data-feed-state role="status">ცოცხალი განახლებები</span>
</header>

<!-- ==================== FILTERS ==================== -->
<div class="filters-container">
  
  <!-- Date row (Optional, based on your UI) -->
  <div class="filter-row align-left" style="max-width: 1200px; margin-bottom: 8px;">
    <div style="display: flex; gap: 8px; align-items: center;">
      <span class="filter-label">თარიღი:</span>
      <button type="button" class="filter-btn active" data-day="today">დღეს</button>
      <button type="button" class="filter-btn" data-day="tomorrow">ხვალ</button>
    </div>
  </div>

  <!-- Sports -->
  <div class="filter-row">
    <span class="filter-label">სპორტი:</span>
    <button type="button" class="filter-btn active" data-sport="football">ფეხბურთი</button>
    <button type="button" class="filter-btn" data-sport="tennis">ჩოგბურთი</button>
    <button type="button" class="filter-btn" data-sport="basketball">კალათბურთი</button>
    <button type="button" class="filter-btn" data-sport="cricket">კრიკეტი</button>
    <button type="button" class="filter-btn" data-sport="icehockey">ყინულის ჰოკეი</button>
    <button type="button" class="filter-btn" data-sport="americanfootball">ამერიკული ფეხბურთი</button>
    <button type="button" class="filter-btn" data-sport="baseball">ბეისბოლი</button>
  </div>

  <!-- Markets (Based on your screenshot) -->
  <div class="filter-row">
    <span class="filter-label">მარკეტები:</span>
    <button type="button" class="filter-btn active" data-market="match">მატჩ ოდსი (1X2)</button>
    <button type="button" class="filter-btn" data-market="0.5">მეტი/ნაკლები 0.5</button>
    <button type="button" class="filter-btn" data-market="1.5">მეტი/ნაკლები 1.5</button>
    <button type="button" class="filter-btn" data-market="2.5">მეტი/ნაკლები 2.5</button>
    <button type="button" class="filter-btn" data-market="3.5">მეტი/ნაკლები 3.5</button>
    <button type="button" class="filter-btn" data-market="4.5">მეტი/ნაკლები 4.5</button>
    <button type="button" class="filter-btn" data-market="btts">ორივე გაიტანს (კი/არა)</button>
    <button type="button" class="filter-btn" data-market="first-match">პირველი ტაიმი · მატჩ ოდსი (1X2)</button>
    <button type="button" class="filter-btn" data-market="first-0.5">პირველი ტაიმი · მეტი/ნაკლები 0.5</button>
    <button type="button" class="filter-btn" data-market="first-1.5">პირველი ტაიმი · მეტი/ნაკლები 1.5</button>
  </div>
</div>

<!-- ==================== MAIN TABLE ==================== -->
<main class="container" id="matchVolume" data-source="{{ route('volume-rating.data') }}" data-locale="ka">
  
  <div class="table-header" data-table-header>
    <div>მატჩი</div>
    <div>1 (მასპინძელი)</div>
    <div>X (ფრე)</div>
    <div>2 (სტუმარი)</div>
    <div>მთლიანი ვოლუმი</div>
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