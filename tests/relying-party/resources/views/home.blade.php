@extends('layout')

@section('content')
    @guest
        <div class="card">
            <h2>Welcome to {{ config('app.name') }}</h2>
            <p>You sign in to this app with your company account.</p>
            <a class="button" href="{{ route('login') }}">Sign in</a>
        </div>
    @else
        <div class="card">
            <h2>Signed in</h2>
            <dl>
                <dt>Name</dt><dd data-testid="name">{{ $user->name }}</dd>
                <dt>Email</dt><dd data-testid="email">{{ $user->email }}</dd>
                <dt>Assurance (acr)</dt><dd data-testid="acr">{{ $user->claim('acr') }}</dd>
                <dt>Methods (amr)</dt><dd data-testid="amr">{{ implode(', ', (array) $user->claim('amr')) }}</dd>
                @if ($user->claim('auth_time') !== null)
                    <dt>Verified at (auth_time)</dt>
                    <dd data-testid="auth-time" data-value="{{ $user->claim('auth_time') }}">{{ \Illuminate\Support\Carbon::createFromTimestamp($user->claim('auth_time'))->toDateTimeString() }} ({{ \Illuminate\Support\Carbon::createFromTimestamp($user->claim('auth_time'))->diffForHumans() }})</dd>
                @endif
            </dl>
            <p>
                <a class="button" href="{{ route('danger-zone') }}">Danger zone</a>
                @if (Route::has('teams.index'))
                    <a class="button" href="{{ route('teams.index') }}">Teams</a>
                @endif
            </p>
        </div>

        @if (filled($user->password))
            <div class="card">
                <h2>Two-factor authentication</h2>
                @if ($user->hasEnabledTwoFactorAuthentication())
                    <p>Two-factor authentication is on. Keep these recovery codes somewhere safe; each signs you in once without your authenticator app.</p>
                    <pre>{{ implode("\n", $user->recoveryCodes()) }}</pre>
                    <form method="post" action="{{ route('two-factor.disable') }}">@csrf @method('DELETE')<button type="submit">Turn off two-factor</button></form>
                @elseif ($user->two_factor_secret !== null)
                    <p>Scan this with your authenticator app, then enter the code it shows.</p>
                    {!! $user->twoFactorQrCodeSvg() !!}
                    @if ($errors->confirmTwoFactorAuthentication->any())<p class="error" role="alert">{{ $errors->confirmTwoFactorAuthentication->first() }}</p>@endif
                    <form method="post" action="{{ route('two-factor.confirm') }}">
                        @csrf
                        <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" required>
                        <button type="submit">Confirm</button>
                    </form>
                @else
                    <form method="post" action="{{ route('two-factor.enable') }}">@csrf<button type="submit">Turn on two-factor</button></form>
                @endif
            </div>

            <div class="card">
                <h2>Company account</h2>
                @if ($user->sub !== null)
                    <p>Your company account is connected: you can sign in with it too.</p>
                    <form method="post" action="{{ route('oidc.unlink') }}">@csrf @method('DELETE')<button type="submit">Disconnect your company account</button></form>
                @else
                    <form method="post" action="{{ route('oidc.link') }}">@csrf<button type="submit">Connect your company account</button></form>
                @endif
            </div>
        @endif

        <div class="card">
            <h2>What this app stores about you</h2>
            <p>Your row in this app's <code>users</code> table.@unless (filled($user->password)) Your name and email come from the sign in, and are kept only in your session.@endunless</p>
            <pre data-testid="stored-row">{{ json_encode(Arr::except($user->getAttributes(), $user->getHidden()), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) }}</pre>
        </div>
    @endguest
@endsection
