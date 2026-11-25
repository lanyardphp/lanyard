<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Vite;
use Illuminate\View\View;
use Inertia\Inertia;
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
 * console before anything is blocked. Only a page whose URL is its route's
 * path alone, with no route parameters and no query string, names the
 * report URI: a report's document-uri is the page's URL, so a one-time
 * token in it (a password reset's, an email change's, a signed URL's
 * signature, or any a later route carries under another name) would go to
 * the collector too. An Inertia visit keeps the policy of the page first
 * loaded, so a visit to such a page loads it in full instead
 * (wouldKeepReportingFrom()). Lanyard's own pages carry their own, stricter
 * policy and don't get this one.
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
        if ($this->wouldKeepReportingFrom($request)) {
            return Inertia::location($request->fullUrl());
        }

        $nonce = Vite::useCspNonce();

        $response = $next($request);

        if ($this->isTheShell($response)) {
            $header = config('app.content_security_policy.enforce') ? 'Content-Security-Policy' : 'Content-Security-Policy-Report-Only';
            $response->headers->set($header, $this->policy($nonce, $this->reportUriFor($request)), replace: false);
        }

        return $response;
    }

    /**
     * An Inertia visit (X-Inertia, GET, a redirect it follows included) to a
     * page that may send no reports, while reports go somewhere: the browser
     * keeps the policy of the page it first loaded, report-uri and all, and
     * would report from this one's URL. Answered with a full page load
     * instead (409 with X-Inertia-Location), which gets this page's own
     * policy, before the page's controller runs.
     */
    private function wouldKeepReportingFrom(Request $request): bool
    {
        $reportUri = config('app.content_security_policy.report_uri');

        return $request->isMethod('GET') && $request->header('X-Inertia') !== null
            && is_string($reportUri) && $reportUri !== ''
            && $this->reportUriFor($request) === null;
    }

    /** The full page Inertia answers a first visit with, not its JSON for a visit after that. */
    private function isTheShell(Response $response): bool
    {
        $view = $response instanceof \Illuminate\Http\Response ? $response->getOriginalContent() : null;

        return $view instanceof View && $view->name() === 'app';
    }

    /** @param  string|null  $reportUri  where violation reports go, or null for none (reportUriFor()) */
    private function policy(string $nonce, ?string $reportUri): string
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

        if ($reportUri !== null) {
            $directives['report-uri'] = $reportUri;
        }

        return implode('; ', array_map(fn (string $name, string $value) => "{$name} {$value}", array_keys($directives), $directives));
    }

    /**
     * Where this page's violation reports go (CSP_REPORT_URI): nowhere
     * unless its URL can hold no secret, a route with no parameters and no
     * query string. A report would send on whatever the URL holds, a
     * password reset's or an email change's token, an email verification's
     * hash or a signed URL's signature, and a route or query added later
     * may hold one under any name.
     */
    private function reportUriFor(Request $request): ?string
    {
        $reportUri = config('app.content_security_policy.report_uri');
        $route = $request->route();

        if (! is_string($reportUri) || $reportUri === '' || ! $route instanceof Route) {
            return null;
        }

        return $route->parameterNames() === [] && $request->getQueryString() === null ? $reportUri : null;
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
