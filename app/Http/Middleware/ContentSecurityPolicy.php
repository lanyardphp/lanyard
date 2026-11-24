<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\Response;

/**
 * A CSP for the Inertia shell (app.blade.php), which serves the sign-in,
 * password and two-factor pages. Script runs only from this origin (the
 * built assets, or the Vite dev server while it runs) or with this
 * response's nonce, which Vite puts on every tag it writes and the shell on
 * its inline script. Style keeps 'unsafe-inline': Radix's scroll lock,
 * sonner and Inertia's progress bar inject <style> elements without a nonce.
 *
 * Sent as Content-Security-Policy-Report-Only until the host sets
 * CSP_ENFORCE=true (app.content_security_policy.enforce), so a page that
 * needs more than this shows up in reports (CSP_REPORT_URI) or the browser's
 * console before anything is blocked. A page whose URL carries a one-time
 * token (a route's token or hash, or a signed URL's signature) names no
 * report URI: a report's document-uri is that URL, token and all. Lanyard's
 * own pages carry their own, stricter policy and don't get this one.
 *
 * Not form-action: browsers hold a form's redirect to it too, and signing in
 * redirects on to a client's authorize request. Not frame-ancestors either:
 * DenyFraming sends that as a policy of its own, already enforced, next to
 * this one.
 */
class ContentSecurityPolicy
{
    /**
     * @param  Closure(Request): (Response)  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $nonce = Vite::useCspNonce();

        $response = $next($request);

        if ($this->isTheShell($response)) {
            $header = config('app.content_security_policy.enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $response->headers->set($header, $this->policy($nonce, $this->carriesASecret($request)), replace: false);
        }

        return $response;
    }

    /** The full page Inertia answers a first visit with, not its JSON for a visit after that. */
    private function isTheShell(Response $response): bool
    {
        $view = $response instanceof \Illuminate\Http\Response ? $response->getOriginalContent() : null;

        return $view instanceof View && $view->name() === 'app';
    }

    private function policy(string $nonce, bool $withoutReports): string
    {
        $assets = array_values(array_unique(array_filter([$this->devServer(), $this->origin((string) config('app.asset_url'))])));
        $from = fn (string ...$sources) => implode(' ', [...$sources, ...$assets]);

        $directives = [
            'default-src' => "'self'",
            'script-src' => $from("'self'", "'nonce-{$nonce}'"),
            'style-src' => $from("'self'", "'unsafe-inline'"),
            'font-src' => $from("'self'"),
            'img-src' => $from("'self'", 'data:'),
            'connect-src' => implode(' ', ["'self'", ...$this->hotModuleReloading()]),
            'object-src' => "'none'",
            'base-uri' => "'self'",
        ];

        if (! $withoutReports && is_string($reportTo = config('app.content_security_policy.report_uri')) && $reportTo !== '') {
            $directives['report-uri'] = $reportTo;
        }

        return implode('; ', array_map(fn (string $name, string $value) => "{$name} {$value}", array_keys($directives), $directives));
    }

    /**
     * Whether the page's URL holds a one-time secret: a password reset's or
     * an email change's token, an email verification's hash, or a signed
     * URL's signature, any of which a violation report would send on.
     */
    private function carriesASecret(Request $request): bool
    {
        $route = $request->route();

        return ($route instanceof Route && ($route->hasParameter('token') || $route->hasParameter('hash')))
            || $request->query->has('signature');
    }

    /** The Vite dev server's origin while it runs (public/hot), which serves the scripts, styles and fonts then. */
    private function devServer(): ?string
    {
        if (! Vite::isRunningHot()) {
            return null;
        }

        return $this->origin((string) file_get_contents(Vite::hotFile()));
    }

    /** @return list<string> the dev server's origin and its websocket, for hot module reloading */
    private function hotModuleReloading(): array
    {
        $origin = $this->devServer();

        if ($origin === null) {
            return [];
        }

        return [$origin, 'ws'.substr($origin, 4)];
    }

    /** The scheme, host and port of an absolute http(s) URL; null for anything else. */
    private function origin(string $url): ?string
    {
        $parts = parse_url(trim($url));

        if (! is_array($parts) || ! in_array($parts['scheme'] ?? null, ['http', 'https'], true) || ! isset($parts['host'])) {
            return null;
        }

        return $parts['scheme'].'://'.$parts['host'].(isset($parts['port']) ? ':'.$parts['port'] : '');
    }
}
