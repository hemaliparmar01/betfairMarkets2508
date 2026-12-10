<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="scroll-smooth">
<head>
    @include('users.partials.google-tag-manager-head')
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <meta name="broadcast-auth-batch-url" content="{{ route('broadcasting.auth.batch', absolute: false) }}">
    <title>{{ $seo['title'] ?? trim($__env->yieldContent('title', __('BF Markets · Data Terminal'))) }}</title>
    <meta name="robots" content="{{ $seo['robots'] }}">
    <link rel="canonical" href="{{ $seo['canonical'] }}">
    @if (! empty($seo['keywords']))
        <meta name="keywords" content="{{ $seo['keywords'] }}">
    @endif
    @if ($seo['description'])
        <meta name="description" content="{{ $seo['description'] }}">
        <meta property="og:title" content="{{ $seo['title'] ?? trim($__env->yieldContent('title')) }}">
        <meta property="og:description" content="{{ $seo['social_description'] ?? $seo['description'] }}">
        <meta property="og:type" content="website">
        <meta property="og:url" content="{{ $seo['canonical'] }}">
        <meta property="og:site_name" content="{{ $seo['site_name'] ?? 'BF Markets Analytics' }}">
        <meta property="og:locale" content="{{ app()->isLocale('ka') ? 'ka_GE' : 'en_US' }}">
        <meta property="og:image" content="{{ $seo['image'] }}">
        @if (! empty($seo['image_width']))
            <meta property="og:image:width" content="{{ $seo['image_width'] }}">
            <meta property="og:image:height" content="{{ $seo['image_height'] }}">
        @endif
        <meta property="og:image:alt" content="BF Markets Analytics">
        <meta name="twitter:card" content="summary_large_image">
        <meta name="twitter:title" content="{{ $seo['title'] ?? trim($__env->yieldContent('title')) }}">
        <meta name="twitter:description" content="{{ $seo['twitter_description'] ?? $seo['description'] }}">
        <meta name="twitter:image" content="{{ $seo['image'] }}">
        <meta name="twitter:url" content="{{ $seo['canonical'] }}">
    @endif
    @if ($seo['schema'] !== [])
        <script type="application/ld+json">{!! json_encode($seo['schema'], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_THROW_ON_ERROR) !!}</script>
    @endif
    <meta name="author" content="Digital Analytics Group LLC">
    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Inter:wght@400;500;600;700;800&family=Noto+Sans+Georgian:wght@400;500;600;700;800&display=swap" rel="stylesheet">
    <link rel="stylesheet" href="https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.0.0-beta3/css/all.min.css">
    <link rel="icon" data-branding="favicon" href="{{ $branding['assets']['favicon_'.app()->getLocale().'_light'] ?? $branding['defaults']['favicon'] }}">
    @vite(['resources/users/css/app.css', 'resources/users/js/app.js'])
    @stack('head')
    <script>
        window.bfTranslations = {{ Illuminate\Support\Js::from($uiTranslations) }};
        window.bfBranding = {{ Illuminate\Support\Js::from($branding) }};
        window.updateBrandingAssets = (locale = document.documentElement.lang) => {
            const language = locale.toLowerCase().split(/[-_]/)[0];
            const theme = document.body?.classList.contains('dark-mode') ? 'dark' : 'light';
            for (const kind of ['logo', 'favicon']) {
                const fallback = window.bfBranding.defaults[kind];
                const url = window.bfBranding.assets[`${kind}_${language}_${theme}`] || fallback;
                for (const element of document.querySelectorAll(`[data-branding="${kind}"]`)) {
                    const attribute = kind === 'logo' ? 'src' : 'href';
                    element.onerror = () => {
                        element.onerror = null;
                        element.setAttribute(attribute, fallback);
                    };
                    if (element.getAttribute(attribute) !== url) element.setAttribute(attribute, url);
                }
            }
        };
    </script>
</head>
<body class="min-w-0 max-[480px]:!px-2 max-[480px]:!pt-2 [&_a]:cursor-pointer [&_button:enabled]:cursor-pointer @if (request()->routeIs('cricket.*', 'icehockey.*', 'americanfootball.*', 'baseball.*', 'basketball.*', 'tennis.*', 'greyhounds.*', 'horseracing.*')) [&_select]:cursor-pointer [&_summary]:cursor-pointer @endif">
    @include('users.partials.google-tag-manager-body')
    <script>
        try {
            if (localStorage.getItem('bf-markets-theme') === 'dark') {
                document.body.classList.add('dark-mode');
                document.documentElement.style.colorScheme = 'dark';
            }
        } catch {}
        window.updateBrandingAssets();
    </script>
    <div class="app mx-auto w-full rounded-3xl bg-[rgb(var(--surface))] px-6 pb-6 pt-[18px] shadow-[0_16px_48px_var(--shadow-brand-85-2)] max-[800px]:p-3.5 dark:[background:rgb(var(--surface))] dark:[border-color:rgb(var(--border))] [max-width:1480px] [margin:0_auto] [background:rgb(var(--surface))] [border-radius:32px] [box-shadow:0_16px_48px_var(--shadow-brand-85-3)] [padding:20px_28px_32px] [transition:background_0.3s] max-[800px]:[padding:14px] [width:100%] [max-width:100%] [border-radius:24px] [padding:18px_24px_24px] max-[768px]:[padding:14px_14px_20px] max-[768px]:[border-radius:16px]">
        @unless (request()->routeIs('login', 'register', 'customers.verification*', 'login.mobile.*', 'customers.password.*'))
            @include('users.layout.header')
        @endunless
        <main class="min-w-0 max-w-full [overflow-wrap:anywhere] [&_img]:max-w-full [&_img]:h-auto [&_input]:max-w-full [&_textarea]:max-w-full">@yield('content')</main>

        @include('users.layout.footer')
        <button type="button" class="fixed bottom-5 right-5 z-[9999] flex size-11 items-center justify-center rounded-full bg-[var(--surface-heading)] text-2xl text-white" id="scroll-to-top" aria-label="{{ __('Scroll to top') }}">↑</button>
    </div>
    <script>
        document.getElementById('scroll-to-top')?.addEventListener('click', () => window.scrollTo({ top: 0, behavior: 'smooth' }));
    </script>
        <script>
        (() => {
            const timezone = Intl.DateTimeFormat().resolvedOptions().timeZone;
            const savedTimezone = @json(session('local_timezone'));

            if (!timezone || timezone === savedTimezone) {
                return;
            }

            fetch(@json(route('set-timezone', [], false)), {
                method: 'POST',
                credentials: 'same-origin',
                headers: {
                    'Accept': 'application/json',
                    'Content-Type': 'application/json',
                    'X-CSRF-TOKEN': @json(csrf_token()),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({ timezone })
            })
                .then((response) => {
                    if (!response.ok) {
                        throw new Error(`Timezone request failed with status ${response.status}`);
                    }

                    return response.json();
                })
                .then((data) => {
                    if (data.timezone === timezone) {
                        window.location.reload();
                    }
                })
                .catch((error) => {
                    console.error('Unable to store timezone in session:', error);
                });
        })();
    </script>
    @stack('js')
    @auth('customers')
        <div id="alert-popup-container" data-popups-url="{{ route('notifications.popups') }}" data-since="{{ now()->timestamp }}" data-customer-id="{{ auth('customers')->id() }}" data-popup-enabled="{{ auth('customers')->user()->popup_enabled ?? true ? '1' : '0' }}" data-preferences-url="{{ route('notifications.update') }}" class="pointer-events-none fixed right-4 top-4 z-[11000] flex w-[min(420px,calc(100%-2rem))] flex-col gap-3" aria-live="polite"></div>
    @endauth
@include('users.partials.session-access-guard')
</body>
</html>
