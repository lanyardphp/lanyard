<?php

namespace Lanyard\Http;

use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use Lanyard\Http\Responses\BearerChallenge;
use Lanyard\Models\AccessToken;
use Lanyard\OAuth\OpaqueAccessToken;
use Lanyard\Support\UtcDateTime;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;

/**
 * The access token a request to one of Lanyard's protected resources
 * carries, read once and remembered on the request: in the Authorization
 * header, or in a form-encoded POST body (RFC 6750 2.1, 2.2).
 */
final readonly class BearerToken
{
    private const string ATTRIBUTE = 'lanyard.bearer_token';

    public function __construct(private ClockInterface $clock, private Tables $tables, private OpaqueAccessToken $tokens) {}

    /** The token, checked: one of ours, not revoked or expired, its client not revoked. Null when none checks out. */
    public function of(Request $request): ?AccessToken
    {
        if (! $request->attributes->has(self::ATTRIBUTE)) {
            $request->attributes->set(self::ATTRIBUTE, $this->find(self::sent($request)));
        }

        return $request->attributes->get(self::ATTRIBUTE);
    }

    /**
     * The token as sent, or '' when none was. Sending it both ways is
     * refused (RFC 6750 3.1: "uses more than one method for including an
     * access token").
     *
     * @throws HttpResponseException
     */
    public static function sent(Request $request): string
    {
        $inBody = $request->isMethod('post') && $request->getContentTypeFormat() === 'form' ? $request->request->get('access_token') : null;

        if (! is_string($inBody)) {
            return preg_match('/^Bearer\s+(\S+)$/i', trim((string) $request->headers->get('Authorization')), $matches) === 1 ? $matches[1] : '';
        }

        if ($request->headers->has('Authorization')) {
            throw new HttpResponseException(BearerChallenge::invalidRequest(400, 'Send the access token one way only.'));
        }

        return $inBody;
    }

    /** The token as sent, checked as of() checks it; introspection reads its form parameter this way. */
    public function find(string $token): ?AccessToken
    {
        $id = $this->tokens->idFrom($token);

        return $id === null ? null : AccessToken::query()
            ->whereKey($id)
            ->where('revoked', false)
            ->where('expires_at', '>', UtcDateTime::of($this->clock->now()))
            ->whereIn('client_id', fn ($clients) => $clients->select('id')->from($this->tables->name('clients'))->where('revoked', false))
            ->first();
    }
}
