<!DOCTYPE html>
@php
    // The appearance cookie's theme when it names one, else the system's:
    // a class on <html>, read here, so the page needs no script.
    $theme = in_array($appearance ?? null, ['light', 'dark'], true) ? $appearance : null;

    // The webfonts the build downloaded, as the @font-face rules Vite would
    // print, served from this origin (font-src 'self').
    $fonts = preg_match('#<style[^>]*>(.*)</style>#s', (string) Vite::fonts(), $fontStyle) ? $fontStyle[1] : '';

    $dark = '--ink: #e8eaee; --soft: #c3c8d1; --muted-ink: #9aa1ae; --ground: #0d0f14; --ground-2: #12151c; --paper: #161922; --line: #2c313c; --hairline: #222631; --field-line: #626875; --signal: #3d8bff; --link: #5a9cff; --off-ink: #9aa1ae; --float: 0 1px 2px rgba(0, 0, 0, 0.4), 0 16px 36px -18px rgba(0, 0, 0, 0.8); color-scheme: dark;';

    // The policy names this stylesheet by its hash, worked out here from the
    // stylesheet itself, so the two can't drift: change the style freely.
    // The colours are app.css's (tests/Feature/Oidc/PageThemeTest.php).
    $pageStyle = $fonts.<<<CSS
        :root { --ink: #111318; --soft: #3a3f4b; --muted-ink: #5b6170; --ground: #f5f6f8; --ground-2: #eef0f3; --paper: #ffffff; --line: #d9dde3; --hairline: #e6e9ee; --field-line: #828894; --signal: #2b7bff; --link: #1e66d8; --off-ink: #6b7180; --float: 0 1px 2px rgba(17, 19, 24, 0.05), 0 16px 36px -18px rgba(17, 19, 24, 0.25); color-scheme: light; }
        @media (prefers-color-scheme: dark) { :root:not(.light) { {$dark} } }
        :root.dark { {$dark} }
        * { box-sizing: border-box; }
        body { margin: 0; min-height: 100vh; display: flex; flex-direction: column; gap: 24px; background: var(--ground); color: var(--ink); font: 400 15px/1.5 Geist, ui-sans-serif, system-ui, -apple-system, 'Segoe UI', sans-serif; -webkit-font-smoothing: antialiased; }
        header { display: flex; align-items: center; gap: 10px; padding: 20px 24px; font-size: 16px; font-weight: 600; }
        .tile { display: grid; place-items: center; width: 32px; height: 32px; border-radius: 9px; background: var(--ink); color: var(--paper); font-size: 15px; }
        main { width: min(400px, calc(100% - 32px)); margin: auto; padding: 26px 24px 24px; background: var(--paper); border: 1px solid var(--line); border-radius: 14px; box-shadow: var(--float); }
        main > * { margin: 0; }
        main > * + * { margin-top: 18px; }
        main > h1 + p { margin-top: 8px; }
        footer { display: flex; flex-wrap: wrap; justify-content: center; gap: 8px 20px; padding: 16px 24px 24px; color: var(--muted-ink); font-size: 13px; }
        .host, .facts dd { font-family: 'JetBrains Mono', ui-monospace, SFMono-Regular, Menlo, monospace; font-size: 12px; }
        h1 { font: 500 23px/1.15 'Funnel Display', Geist, ui-sans-serif, system-ui, sans-serif; letter-spacing: -0.02em; text-wrap: balance; }
        p { color: var(--muted-ink); font-size: 14.5px; line-height: 1.55; }
        a { color: var(--link); text-underline-offset: 3px; }
        a:hover { color: var(--ink); }
        :focus-visible { outline: 2px solid var(--signal); outline-offset: 3px; }
        a:focus-visible { border-radius: 6px; }
        svg { display: block; flex: none; }
        .off { fill: var(--off-ink); }
        .dash { stroke: var(--paper); }
        .tick { margin-top: 2px; stroke: var(--signal); }
        .status { width: fit-content; padding: 2px 9px; border: 1px solid var(--line); border-radius: 999px; font-size: 12px; font-weight: 500; }
        .scopes { padding: 0; list-style: none; border: 1px solid var(--line); border-radius: 10px; color: var(--soft); font-size: 14px; }
        .scopes li { display: flex; gap: 10px; align-items: flex-start; padding: 10px 12px; border-bottom: 1px solid var(--hairline); }
        .scopes li:last-child { border-bottom: 0; }
        .muted { color: var(--muted-ink); }
        .facts { display: grid; grid-template-columns: auto 1fr; align-items: baseline; gap: 4px 12px; padding: 10px 12px; background: var(--ground-2); border-radius: 10px; color: var(--muted-ink); font-size: 13px; }
        .facts dd { margin: 0; color: var(--soft); overflow-wrap: anywhere; }
        .warning, .error { display: flex; gap: 8px; align-items: flex-start; color: var(--ink); font-size: 14px; }
        .warning { padding: 10px 12px; border: 1px solid var(--line); border-radius: 10px; }
        .warning svg, .error svg { margin-top: 2px; }
        label { display: block; color: var(--soft); font-size: 13px; font-weight: 500; }
        .optional { color: var(--muted-ink); font-weight: 400; }
        input[type=text] { display: block; width: 100%; min-height: 44px; margin: 6px 0 0; padding: 0 12px; border: 1px solid var(--field-line); border-radius: 8px; background: var(--paper); color: var(--ink); font: inherit; }
        input[aria-invalid=true] { border-color: var(--ink); box-shadow: 0 0 0 1px var(--ink); }
        .error { margin: 8px 0 0; }
        .actions { display: grid; gap: 8px; text-align: center; }
        .actions:has(.secondary) { grid-template-columns: 1fr 1fr; }
        form .actions { margin-top: 18px; }
        .actions a { display: flex; align-items: center; justify-content: center; min-height: 44px; font-size: 14px; font-weight: 500; }
        button { min-height: 44px; padding: 10px 16px; border: 1px solid var(--ink); border-radius: 8px; background: var(--ink); color: var(--ground); font: inherit; font-weight: 500; line-height: 1.3; cursor: pointer; }
        button:hover { background: var(--soft); border-color: var(--soft); }
        button.secondary { background: var(--paper); border-color: var(--line); color: var(--ink); }
        button.secondary:hover { background: var(--ground-2); }
    CSS;
    $pageStyleHash = base64_encode(hash('sha256', $pageStyle, true));
@endphp
<html lang="en"@if ($theme) class="{{ $theme }}"@endif>
<head>
    <meta charset="utf-8">
    {{-- Nothing but the stylesheet below, by its hash, and this origin's images (the favicon) and fonts. A view extending this layout gets no script. Not form-action, which browsers also hold a form's redirect to, and that goes to the client. --}}
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self'; style-src 'sha256-{{ $pageStyleHash }}'; font-src 'self'; base-uri 'none'">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <style>{!! $pageStyle !!}</style>
</head>
<body>
    <header><span class="tile" aria-hidden="true">{{ mb_strtoupper(mb_substr(config('app.name'), 0, 1)) }}</span>{{ config('app.name') }}</header>
    <main>@yield('content')</main>
    <footer><span class="host">{{ request()->getHttpHost() }}</span><span>Runs on Lanyard</span></footer>
</body>
</html>
