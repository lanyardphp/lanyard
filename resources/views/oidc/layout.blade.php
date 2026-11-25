<!DOCTYPE html>
<html lang="en">
@php
    // The policy names this stylesheet by its hash, worked out here from the
    // stylesheet itself, so the two can't drift: change the style freely.
    $pageStyle = <<<'CSS'
        body { margin: 0; min-height: 100vh; display: grid; place-items: center; font: 15px/1.5 system-ui, sans-serif; background: #fafafa; color: #171717; }
        main { width: min(420px, calc(100vw - 32px)); background: #fff; border: 1px solid #e5e5e5; border-radius: 12px; padding: 28px; }
        h1 { font-size: 20px; margin: 0 0 8px; }
        .actions { display: flex; gap: 12px; margin-top: 20px; align-items: center; }
        button { font: inherit; background: #171717; color: #fff; border: 0; border-radius: 8px; padding: 9px 16px; cursor: pointer; }
        a { color: inherit; }
        label { display: block; font-weight: 600; margin-top: 16px; }
        input[type=text] { box-sizing: border-box; width: 100%; font: inherit; border: 1px solid #d4d4d4; border-radius: 8px; padding: 8px 12px; margin-top: 4px; }
        .optional { font-weight: 400; color: #525252; }
        .status { font-weight: 600; }
        .error { color: #b91c1c; margin: 4px 0 0; }
        button.secondary { background: #fff; color: #171717; box-shadow: inset 0 0 0 1px #d4d4d4; }
        .scopes { margin: 8px 0 0; padding-left: 20px; }
        .muted { color: #525252; }
        .facts { display: grid; grid-template-columns: auto 1fr; gap: 4px 12px; margin: 16px 0 0; color: #525252; }
        .facts dd { margin: 0; color: #171717; overflow-wrap: anywhere; }
        .warning { margin: 16px 0 0; padding: 8px 12px; border-radius: 8px; background: #fffbeb; color: #78350f; }
    CSS;
    $pageStyleHash = base64_encode(hash('sha256', $pageStyle, true));
@endphp
<head>
    <meta charset="utf-8">
    {{-- Nothing but the stylesheet below, by its hash, and this origin's images (the favicon). A view extending this layout gets no script. Not form-action, which browsers also hold a form's redirect to, and that goes to the client. --}}
    <meta http-equiv="Content-Security-Policy" content="default-src 'none'; img-src 'self'; style-src 'sha256-{{ $pageStyleHash }}'; base-uri 'none'">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title') · {{ config('app.name') }}</title>
    <style>{!! $pageStyle !!}</style>
</head>
<body><main>@yield('content')</main></body>
</html>
