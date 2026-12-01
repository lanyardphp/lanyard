<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>@yield('title', config('app.name'))</title>
    <style>
        :root { --brand: {{ preg_match('/^#[0-9a-f]{6}$/i', (string) config('app.color')) ? config('app.color') : '#334155' }}; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 15px/1.5 system-ui, sans-serif; color: #0f172a; background: #f8fafc; }
        header { background: var(--brand); color: #fff; padding: 14px 24px; display: flex; gap: 16px; align-items: center; }
        header h1 { font-size: 18px; margin: 0; flex: 1; }
        header a, header button { color: #fff; }
        main { max-width: 760px; margin: 24px auto; padding: 0 16px; }
        .card { background: #fff; border: 1px solid #e2e8f0; border-radius: 8px; padding: 16px 20px; margin-bottom: 16px; }
        .card h2 { font-size: 16px; margin: 0 0 8px; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 4px 16px; margin: 0; }
        dt { color: #64748b; }
        dd { margin: 0; overflow-wrap: anywhere; }
        pre { background: #0f172a; color: #e2e8f0; padding: 12px; border-radius: 6px; overflow-x: auto; font-size: 13px; }
        .button, button { display: inline-block; background: var(--brand); color: #fff; border: 0; border-radius: 6px; padding: 8px 14px; font: inherit; cursor: pointer; text-decoration: none; }
        header button { background: rgba(255,255,255,.18); }
        .error { background: #fef2f2; border-color: #fecaca; color: #991b1b; }
        .status { background: #f0fdf4; border-color: #bbf7d0; color: #166534; }
        input[type=email], input[type=text], input[type=password] { font: inherit; padding: 7px 10px; border: 1px solid #cbd5e1; border-radius: 6px; min-width: 260px; }
        table { border-collapse: collapse; width: 100%; }
        td, th { text-align: left; padding: 6px 8px; border-bottom: 1px solid #e2e8f0; }
    </style>
</head>
<body>
<header>
    <h1><a href="{{ route('home') }}" style="text-decoration:none">{{ config('app.name') }}</a></h1>
    @auth
        <span data-testid="signed-in-as">{{ auth()->user()->name }}</span>
        <form method="post" action="{{ route(config('lanyard-connect.routes.names.sign_out')) }}">@csrf<button type="submit">Sign out</button></form>
    @endauth
</header>
<main>
    @if (session('error'))
        <div class="card error" role="alert">{{ session('error') }}</div>
    @endif
    @if (session('status'))
        <div class="card status" role="status">{{ session('status') }}</div>
    @endif
    @yield('content')
</main>
</body>
</html>
