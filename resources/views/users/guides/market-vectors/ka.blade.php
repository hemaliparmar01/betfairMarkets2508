<!DOCTYPE html>
<html lang="ka" dir="ltr">
<head>
<meta charset="UTF-8">
<meta name="csrf-token" content="{{ csrf_token() }}">
@if (\Illuminate\Support\Facades\Route::has('broadcasting.auth.batch'))
<meta name="broadcast-auth-batch-url" content="{{ route('broadcasting.auth.batch', absolute: false) }}">
@endif
<meta name="viewport" content="width=device-width, initial-scale=1.0, viewport-fit=cover">
<meta name="theme-color" content="#faf9f6">
<link rel="icon" type="image/png" href="{{ asset('favicon.png') }}">
<meta name="color-scheme" content="light dark">

<!-- ==================== SEO ==================== -->
<title>ბაზრის ტენდენციების წაკითხვის გზამკვლევი | Betfair ვოლუმი და ვექტორები</title>
<meta name="description" content="9 მატჩის მაგალითი — როგორ ვკითხულობთ Betfair-ის ვოლუმს, კოეფიციენტების მოძრაობას და ბაზრის ვექტორებს მატჩამდე. A–F დონის იერარქია, 5 ნაბიჯი და პრაქტიკული წესები.">
<meta name="keywords" content="Betfair ვოლუმი, ბაზრის ვექტორები, კოეფიციენტების მოძრაობა, Pinnacle, მატჩამდელი ანალიზი, ფსონების სტრატეგია, Betfair matched volume, value betting">
<meta name="author" content="BF Markets Analytics">
<meta name="robots" content="index, follow, max-image-preview:large, max-snippet:-1">
<link rel="canonical" href="{{ route('market-vectors-guide', ['locale' => 'ka']) }}">

<!-- Open Graph -->
<meta property="og:type" content="article">
<meta property="og:locale" content="ka_GE">
<meta property="og:site_name" content="BF Markets Analytics">
<meta property="og:title" content="ბაზრის ტენდენციების წაკითხვის გზამკვლევი">
<meta property="og:description" content="9 მატჩის მაგალითი — Betfair ვოლუმი, კოეფიციენტების მოძრაობა და ვექტორები. A–F იერარქია და 5 ნაბიჯი.">
<meta property="og:url" content="{{ route('market-vectors-guide', ['locale' => 'ka']) }}">
<meta property="og:image" content="{{ asset('images/seo/odds-monitor.png') }}">
<meta property="og:image:width" content="1200">
<meta property="og:image:height" content="630">
<meta property="og:image:alt" content="ბაზრის ვექტორების ანალიზი — 9 მატჩი">
<meta property="article:published_time" content="2026-12-10T00:00:00+04:00">
<meta property="article:section" content="ანალიტიკა">

<!-- Twitter -->
<meta name="twitter:card" content="summary_large_image">
<meta name="twitter:title" content="ბაზრის ტენდენციების წაკითხვის გზამკვლევი">
<meta name="twitter:description" content="9 მატჩის მაგალითი — Betfair ვოლუმი, კოეფიციენტების მოძრაობა და ვექტორები.">
<meta name="twitter:image" content="{{ asset('images/seo/odds-monitor.png') }}">

<!-- hreflang -->
<link rel="alternate" hreflang="ka" href="{{ route('market-vectors-guide', ['locale' => 'ka']) }}">
<link rel="alternate" hreflang="en" href="{{ route('market-vectors-guide', ['locale' => 'en']) }}">
<link rel="alternate" hreflang="x-default" href="{{ route('market-vectors-guide', ['locale' => 'en']) }}">

<!-- ==================== PERFORMANCE ==================== -->
<link rel="preconnect" href="https://fonts.googleapis.com">
<link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
<link href="https://fonts.googleapis.com/css2?family=Noto+Sans+Georgian:wght@400;700;900&family=Noto+Serif+Georgian:wght@400;700&display=swap" rel="stylesheet">
<link rel="preconnect" href="https://www.googletagmanager.com" crossorigin>
<link rel="dns-prefetch" href="https://www.googletagmanager.com">
<link rel="preload" as="image" href="{{ asset('img/market-vectors/2026-12-10/screen1.png') }}" fetchpriority="high">

<!-- ==================== JSON-LD ==================== -->
<script type="application/ld+json">
{
  "@@context": "https://schema.org",
  "@type": "Article",
  "headline": "ბაზრის ტენდენციების წაკითხვის გზამკვლევი",
  "description": "9 მატჩის მაგალითი — Betfair ვოლუმი, კოეფიციენტების მოძრაობა და ბაზრის ვექტორები.",
  "inLanguage": "ka",
  "datePublished": "2026-12-10",
  "dateModified": "{{ $latestDate }}",
  "author": { "@type": "Organization", "name": "BF Markets Analytics" },
  "publisher": {
    "@type": "Organization",
    "name": "BF Markets Analytics",
    "logo": { "@type": "ImageObject", "url": "{{ asset('logo.png') }}" }
  },
  "mainEntityOfPage": { "@type": "WebPage", "@id": "{{ route('market-vectors-guide', ['locale' => 'ka']) }}" },
  "image": "{{ asset('images/seo/odds-monitor.png') }}"
}
</script>

<!-- ==================== GTM ==================== -->
@include('users.partials.google-tag-manager-head')
<!-- End Google Tag Manager -->

<style>
  :root{
    --paper:#faf9f6; --ink:#1f2328; --muted:#6b7280;
    --accent:#b45309; --line:#e5e0d5;
    --green:#15803d; --red:#b91c1c; --amber:#b45309; --blue:#1d4ed8;
  }
  *{box-sizing:border-box; margin:0; padding:0}
  html{-webkit-text-size-adjust:100%; scroll-behavior:smooth}
  body{
    font-family:'Noto Serif Georgian', Georgia, 'Times New Roman', serif;
    background:var(--paper); color:var(--ink);
    line-height:1.75; font-size:clamp(16px,1.05vw + 12px,18px);
    padding:clamp(20px,4vw,40px) clamp(14px,3vw,20px);
    -webkit-font-smoothing:antialiased;
  }
  .wrap{max-width:820px; margin:0 auto}

  :focus-visible{outline:3px solid var(--accent); outline-offset:3px; border-radius:3px}

  header{border-bottom:3px double var(--line); padding-bottom:20px; margin-bottom:30px}
  .kicker{
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-size:.75rem;
    letter-spacing:2px; text-transform:uppercase;
    color:var(--accent); font-weight:700; margin-bottom:10px;
  }
  h1{font-size:clamp(1.55rem,4vw,2.2rem); line-height:1.2; font-weight:700; margin-bottom:12px}
  .lede{font-size:clamp(1rem,1.5vw,1.1rem); color:var(--muted); font-style:italic; line-height:1.6}

  .screens{
    display:grid; grid-template-columns:repeat(auto-fit,minmax(260px,1fr));
    gap:14px; margin:30px 0;
  }
  .screens figure{
    border:1px solid var(--line); background:#fff;
    padding:8px; border-radius:4px; overflow:hidden;
  }
  .screens img{
    width:100%; height:auto; display:block; border-radius:2px;
    aspect-ratio:16/10; object-fit:cover;
    cursor:zoom-in; background:#eee;
  }
  .screens figcaption{
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-size:.75rem;
    color:var(--muted); padding:8px 4px 2px; line-height:1.4;
  }
  .screens figcaption b{color:var(--ink)}

  h2{
    font-size:clamp(1.25rem,3vw,1.5rem); margin:40px 0 14px;
    padding-bottom:6px; border-bottom:1px solid var(--line);
  }
  h3{
    font-size:clamp(1.05rem,2vw,1.15rem); margin:26px 0 8px;
    color:var(--accent); font-weight:700;
  }
  p{margin-bottom:16px}
  strong{color:var(--ink)}
  em{color:var(--muted)}
  ul{margin:0 0 16px 22px}
  li{margin-bottom:6px}

  .match{
    background:#fff; border-left:3px solid var(--line);
    padding:clamp(12px,2vw,16px) clamp(14px,2.5vw,20px);
    margin:14px 0; border-radius:0 6px 6px 0;
  }
  .match.clean{border-left-color:var(--green)}
  .match.risky{border-left-color:var(--red)}
  .match.mixed{border-left-color:var(--amber)}
  .match .name{
    font-weight:700; font-size:clamp(.98rem,1.5vw,1.05rem); margin-bottom:6px;
    display:flex; justify-content:space-between; align-items:baseline;
    gap:12px; flex-wrap:wrap;
  }
  .match .score{
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-size:.85rem;
    font-weight:700; padding:2px 12px; border-radius:20px;
    white-space:nowrap;
  }
  .clean .score{background:#dcfce7; color:var(--green)}
  .risky .score{background:#fee2e2; color:var(--red)}
  .mixed .score{background:#fef3c7; color:var(--amber)}
  .match .data{
    font-family:'Consolas','SF Mono',monospace; font-size:.82rem;
    color:var(--muted); margin-bottom:8px; line-height:1.6;
    word-break:break-word;
  }
  .match .data .up{color:var(--red); font-weight:600}
  .match .data .down{color:var(--green); font-weight:600}
  .match .verdict{font-size:.95rem}

  /* hierarchy */
  .hierarchy{margin:20px 0; border:1px solid var(--line); border-radius:8px; overflow:hidden}
  .hierarchy .h-head{
    display:grid; grid-template-columns:56px 1fr 110px;
    background:#f1ede4; font-family:'Noto Sans Georgian', system-ui, sans-serif;
    font-size:.72rem; font-weight:800; letter-spacing:1px;
    text-transform:uppercase; color:var(--muted);
  }
  .hierarchy .h-head > div{padding:10px 14px}
  .hierarchy .h-row{
    display:grid; grid-template-columns:56px 1fr 110px;
    border-top:1px solid var(--line); background:#fff;
    border-left:4px solid var(--line);
  }
  .hierarchy .h-row.lvl-a{border-left-color:var(--green)}
  .hierarchy .h-row.lvl-b{border-left-color:var(--blue)}
  .hierarchy .h-row.lvl-c{border-left-color:var(--amber)}
  .hierarchy .h-row.lvl-d,
  .hierarchy .h-row.lvl-e,
  .hierarchy .h-row.lvl-f{border-left-color:var(--red)}
  .hierarchy .h-lvl{
    display:flex; align-items:center; justify-content:center;
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-weight:900; font-size:1.35rem;
    padding:14px 0;
  }
  .lvl-a .h-lvl{color:var(--green)}
  .lvl-b .h-lvl{color:var(--blue)}
  .lvl-c .h-lvl{color:var(--amber)}
  .lvl-d .h-lvl,.lvl-e .h-lvl,.lvl-f .h-lvl{color:var(--red)}
  .hierarchy .h-body{padding:14px 16px}
  .hierarchy .h-body .h-sig{font-weight:700; font-size:.98rem; margin-bottom:3px}
  .hierarchy .h-body .h-desc{font-size:.85rem; color:var(--muted); line-height:1.5}
  .hierarchy .h-stars{
    display:flex; align-items:center; justify-content:center;
    font-size:.95rem; color:var(--amber); padding:14px 8px;
    border-left:1px dashed var(--line); white-space:nowrap;
  }

  .rule{
    background:#fff; border:1px solid var(--line);
    border-radius:8px; padding:clamp(14px,2vw,18px) clamp(16px,2.5vw,22px);
    margin:16px 0;
  }
  .rule .tag{
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-size:.72rem;
    font-weight:800; letter-spacing:1px; text-transform:uppercase;
    padding:3px 10px; border-radius:4px; display:inline-block;
    margin-bottom:10px;
  }
  .rule.good .tag{background:#dcfce7; color:var(--green)}
  .rule.warn .tag{background:#fef3c7; color:var(--amber)}
  .rule.bad  .tag{background:#fee2e2; color:var(--red)}

  ol.steps{list-style:none; counter-reset:s; margin:16px 0}
  ol.steps li{
    counter-increment:s; position:relative;
    padding:12px 0 12px 48px; border-bottom:1px dashed var(--line);
  }
  ol.steps li:last-child{border-bottom:none}
  ol.steps li::before{
    content:counter(s); position:absolute; left:0; top:12px;
    width:32px; height:32px; border-radius:50%;
    background:var(--accent); color:#fff;
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-weight:800;
    display:flex; align-items:center; justify-content:center;
    font-size:.9rem;
  }

  .callout{
    background:#fff; border:1px solid var(--line);
    border-left:4px solid var(--accent);
    padding:clamp(14px,2vw,16px) clamp(16px,2.5vw,20px);
    margin:20px 0; border-radius:0 6px 6px 0;
    font-size:.95rem;
  }
  .callout b{color:var(--accent)}

  footer{
    margin-top:50px; padding-top:20px;
    border-top:3px double var(--line);
    font-family:'Noto Sans Georgian', system-ui, sans-serif; font-size:.78rem;
    color:var(--muted); text-align:center; line-height:1.6;
  }

  /* modal */
  .modal{
    display:none; position:fixed; inset:0;
    background:rgba(0,0,0,.92); z-index:1000;
    align-items:center; justify-content:center;
    padding:20px; overscroll-behavior:contain;
  }
  .modal.open{display:flex}
  .modal img{max-width:95vw; max-height:92vh; border-radius:4px}
  .modal .x{
    position:absolute; top:max(16px,env(safe-area-inset-top)); right:24px;
    color:#fff; font-size:2rem; background:none; border:none; cursor:pointer;
    width:44px; height:44px; display:flex; align-items:center; justify-content:center;
    border-radius:50%;
  }
  .modal .x:hover{background:rgba(255,255,255,.12)}

  body.modal-open{overflow:hidden}

  @media(max-width:600px){
    .hierarchy .h-head{display:none}
    .hierarchy .h-row{grid-template-columns:44px 1fr}
    .hierarchy .h-stars{
      grid-column:1/-1; border-left:none;
      border-top:1px dashed var(--line); padding:6px;
    }
    .match .data{font-size:.78rem}
  }
  @media(max-width:380px){
    .screens{grid-template-columns:1fr}
    ol.steps li{padding-left:44px}
  }
  @media(min-width:1400px){
    .wrap{max-width:900px}
    body{font-size:19px}
  }

  @media(prefers-reduced-motion:reduce){
    *{animation:none !important; transition:none !important; scroll-behavior:auto !important}
  }

  @media(prefers-color-scheme:dark){
    :root{
      --paper:#15181d; --ink:#e5e7eb; --muted:#9ca3af;
      --line:#2d3440; --green:#4ade80; --red:#f87171; --amber:#fbbf24; --blue:#60a5fa;
    }
    .screens figure,.match,.rule,.callout,.hierarchy .h-row{background:#1c2027}
    .hierarchy .h-head{background:#232831}
    .clean .score{background:rgba(74,222,128,.15)}
    .risky .score{background:rgba(248,113,113,.15)}
    .mixed .score{background:rgba(251,191,36,.15)}
  }

  @media print{
    body{background:#fff; color:#000; font-size:11pt; padding:0}
    .wrap{max-width:none}
    .screens{grid-template-columns:1fr 1fr}
    .screens img{aspect-ratio:auto; max-height:180px; object-fit:contain}
    .modal,.screens img{cursor:default}
    .match,.rule,.callout,.hierarchy{break-inside:avoid; page-break-inside:avoid}
    h2{break-after:avoid}
    a{color:#000; text-decoration:underline}
    footer{margin-top:20px}
  }

.guide-navigation{display:flex;justify-content:space-between;gap:16px;margin-bottom:22px;font:600 14px system-ui,sans-serif}.guide-navigation a{color:var(--accent);text-underline-offset:3px}.analysis-entry{border-top:2px solid var(--line);margin-top:18px}.analysis-entry>summary{cursor:pointer;padding:18px 0;font-family:system-ui,sans-serif;color:var(--accent);font-weight:750}.analysis-entry>summary span{display:block;font-weight:400;font-size:.8rem;color:var(--muted);margin:4px 0 0 20px}.analysis-content{padding-top:6px}.archive-hint{color:var(--muted);font-size:.9rem}.modal{z-index:20000}.modal img{object-fit:contain}.modal[aria-hidden="true"]{display:none}@media print{.guide-navigation{display:none}.analysis-entry>summary{color:#000}}
</style>
</head>
<body>

<!-- GTM noscript -->
@include('users.partials.google-tag-manager-body')

<main class="wrap" role="main">

<nav class="guide-navigation" aria-label="ინსტრუქციის ნავიგაცია">
<a href="{{ route('football.betfair-odds') }}">← ბეთფეირის კუშები</a>
<div><a href="{{ route('market-vectors-guide', ['locale'=>'en']) }}" lang="en" hreflang="en" >EN</a> · <a href="{{ route('market-vectors-guide', ['locale'=>'ka']) }}" lang="ka" hreflang="ka" aria-current="page">KA</a></div>
</nav>
<header>
  <div class="kicker" aria-hidden="true">ანალიტიკა · ბაზრის ვექტორები</div>
  <h1>როგორ ვკითხულობთ მატჩამდელ ვექტორებს</h1>
  <p class="lede">9 მატჩის მაგალითი — Betfair-ის ვოლუმი, კოეფიციენტების მოძრაობა და დასრულებული შედეგები. ეს არ არის სრულყოფილი, მაგრამ ეს არის პრაქტიკული ანალიზი ამ სქრინების მონაცემებზე დაყრდნობით.</p>
</header>

<section class="analysis-archive" aria-labelledby="archive-heading">
<h2 id="archive-heading">ანალიზების არქივი</h2>
<p class="archive-hint">აირჩიეთ თარიღი მატჩების ანალიზის, მატჩამდელი სქრინშოტების, საბოლოო შედეგებისა და დასკვნების სანახავად.</p>
@foreach ($analyses as $analysis)
<details class="analysis-entry" id="analysis-{{ $analysis['date'] }}" @if ($loop->first) open @endif>
<summary><time datetime="{{ $analysis['date'] }}">{{ $analysis['label'] }}</time><span>მატჩამდელი ანალიზი · სქრინშოტები და საბოლოო შედეგები</span></summary>
<div class="analysis-content">@include($analysis['view'])</div>
</details>
@endforeach
</section>

<footer>
  ანალიზი ეფუძნება 9 მატჩის მატჩამდელ და დასრულებულ მონაცემებს. ეს არ არის ფინანსური რჩევა — გამოიყენეთ როგორც სასწავლო მასალა. © 2026 BF Markets Analytics.
</footer>

</main>

<div class="modal" id="modal" aria-hidden="true" role="dialog" aria-modal="true" aria-label="გასადიდებული სქრინი">
  <button class="x" aria-label="დახურვა">&times;</button>
  <img id="modal-img" src="" alt="">
</div>

<script type="module" src="{{ asset('market-vectors-guide.js') }}?v={{ hash_file('sha256', public_path('market-vectors-guide.js')) }}"></script>
@include('users.partials.platform-alerts')
@include('users.partials.session-access-guard')
</body>
</html>