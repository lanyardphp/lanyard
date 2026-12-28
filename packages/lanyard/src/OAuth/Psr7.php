<?php

namespace Lanyard\OAuth;

use Closure;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response as PsrResponse;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use League\OAuth2\Server\Exception\OAuthServerException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Symfony\Bridge\PsrHttpMessage\Factory\HttpFoundationFactory;
use Symfony\Bridge\PsrHttpMessage\Factory\PsrHttpFactory;
use Symfony\Component\HttpFoundation\Response;

/**
 * Laravel's requests and responses to league's PSR-7 ones and back, with
 * Guzzle's factories named explicitly: no discovery plugin, which a host
 * may block.
 *
 * @internal
 */
final class Psr7
{
    public static function request(Request $request): ServerRequestInterface
    {
        $factory = new HttpFactory;

        return (new PsrHttpFactory($factory, $factory, $factory, $factory))->createRequest($request);
    }

    public static function response(): ResponseInterface
    {
        return new PsrResponse;
    }

    public static function toResponse(ResponseInterface $response): Response
    {
        return (new HttpFoundationFactory)->createResponse($response);
    }

    /**
     * League's answer, or its error as league renders it, no-store (RFC 6749
     * 5.2 at the token endpoint; at the authorization endpoint a redirect
     * once the redirect URI is known to be the client's, shown here before
     * that).
     *
     * @template T
     *
     * @param  Closure(): T  $call
     * @return T
     *
     * @throws HttpResponseException
     */
    public static function orOAuthError(Closure $call): mixed
    {
        try {
            return $call();
        } catch (OAuthServerException $exception) {
            throw new HttpResponseException(self::toResponse($exception->generateHttpResponse(self::response()->withHeader('Cache-Control', 'no-store'))));
        }
    }
}
