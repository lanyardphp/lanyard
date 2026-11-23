<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Sign in is unavailable</title>
    <style>
        body { margin: 0; font: 15px/1.5 system-ui, sans-serif; color: #0f172a; background: #f8fafc; }
        main { max-width: 560px; margin: 64px auto; padding: 0 16px; }
        h1 { font-size: 20px; }
        p[role=alert] { background: #fef2f2; border: 1px solid #fecaca; color: #991b1b; border-radius: 8px; padding: 12px 16px; }
    </style>
</head>
<body>
<main>
    <h1>Sign in is unavailable</h1>
    <p role="alert">{{ $reason }}</p>
    <p>Signing in goes through the identity provider, so nobody can sign in here until it can be reached and trusted again.</p>
</main>
</body>
</html>
