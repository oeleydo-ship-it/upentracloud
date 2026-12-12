<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" @class(['dark' => ($appearance ?? 'system') == 'dark'])>
    <head>
        <meta charset="utf-8">
        <meta name="viewport" content="width=device-width, initial-scale=1">
        <meta name="application-name" content="{{ config('app.name') }}">

        {{-- Inline script to detect system dark mode preference and apply it immediately --}}
        <script nonce="{{ Vite::cspNonce() }}">
            (function() {
                const appearance = '{{ $appearance ?? "system" }}';

                if (appearance === 'system') {
                    const prefersDark = window.matchMedia('(prefers-color-scheme: dark)').matches;

                    if (prefersDark) {
                        document.documentElement.classList.add('dark');
                    }
                }
            })();
        </script>

        {{-- Inline style to set the HTML background color based on our theme in app.css --}}
        <style nonce="{{ Vite::cspNonce() }}">
            html {
                background-color: #f6f8f8;
                font-family: 'Segoe UI', system-ui, -apple-system, BlinkMacSystemFont, sans-serif;
            }

            html.dark {
                background-color: #101818;
            }
        </style>

        {{-- Brand colours (BrandTheme): a super admin's default or the user's own. Printed here so
             the first paint has them; resources/js/lib/brand-theme.ts keeps them current after. --}}
        @php($brandTheme = \App\Domains\Platform\Services\BrandTheme::class)
        <style id="brand-theme" nonce="{{ Vite::cspNonce() }}">{!! $brandTheme::css(app($brandTheme)->effective(auth()->user())) !!}</style>

        {{-- Tab icon: the one uploaded in Admin > Settings, else the Upentra mark. --}}
        @php($favicon = app(\App\Domains\Platform\Services\Favicon::class))
        @if ($faviconUrl = $favicon->url())
            <link rel="icon" href="{{ $faviconUrl }}" type="{{ $favicon->type() }}" data-favicon>
            <link rel="apple-touch-icon" href="{{ $faviconUrl }}" data-favicon>
        @else
            <link rel="icon" href="/favicon.ico" sizes="32x32" data-favicon>
            <link rel="icon" href="/favicon.svg" type="image/svg+xml" data-favicon>
            <link rel="apple-touch-icon" href="/apple-touch-icon.png" data-favicon>
        @endif

        @fonts

        @viteReactRefresh
        @vite(['resources/css/app.css', 'resources/js/app.tsx', "resources/js/pages/{$page['component']}.tsx"])
        <x-inertia::head>
            <title>{{ config('app.name', 'Laravel') }}</title>
        </x-inertia::head>
    </head>
    <body class="font-sans antialiased">
        <x-inertia::app />
    </body>
</html>
