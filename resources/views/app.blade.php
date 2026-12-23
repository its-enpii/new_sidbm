<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta name="robots" content="noindex, nofollow, noarchive, nosnippet">
    <meta name="googlebot" content="noindex, nofollow, noarchive, nosnippet">
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="icon" href="/favicon.ico" sizes="48x48">
    <link rel="icon" href="/favicon.svg" type="image/svg+xml">
    @if (! empty($tenantFaviconUrl))
        <link rel="icon" href="{{ $tenantFaviconUrl }}">
    @endif
    <link rel="apple-touch-icon" href="/icons/apple-touch-icon-180.png">
    <link rel="manifest" href="/manifest.webmanifest">
    <meta name="theme-color" content="#172a5c">
    <meta name="mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-capable" content="yes">
    <meta name="apple-mobile-web-app-status-bar-style" content="black-translucent">
    <meta name="apple-mobile-web-app-title" content="SI DBM">
    <meta name="description" content="Sistem Informasi Dana Bergulir Masyarakat — Siap Audit Kapanpun Siapapun">
    <title inertia>{{ config('app.name', 'Aplikasi Dana Bergulir Masyarakat SI DBM') }}</title>
    @php
        $publicSiteMeta = config('inertia.public_site', []);
    @endphp
    @if (is_array($publicSiteMeta) && is_array($publicSiteMeta['json_ld'] ?? null) && $publicSiteMeta['json_ld'] !== [])
        @foreach ($publicSiteMeta['json_ld'] as $jsonLd)
            <script type="application/ld+json" data-public-page="{{ $publicSiteMeta['path'] }}">{!! $jsonLd !!}</script>
        @endforeach
    @endif
    <script>
        if ('serviceWorker' in navigator) {
            window.addEventListener('load', function() {
                navigator.serviceWorker.register('/sw.js').then(function(reg) {
                    console.log('SIDBM PWA ServiceWorker registered with scope:', reg.scope);
                }).catch(function(err) {
                    console.warn('SIDBM PWA ServiceWorker registration failed:', err);
                });
            });
        }
    </script>
    @routes
    @vite('resources/js/app.js')
    @inertiaHead
</head>
<body>
    @inertia
</body>
</html>
