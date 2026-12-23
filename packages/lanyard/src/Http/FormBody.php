<?php

namespace Lanyard\Http;

use Illuminate\Http\Request;

/**
 * Whether a request's body is a form, and only a form, to every reader of
 * it: PHP (which parses either form type in any case), Laravel (whose
 * isJson() swaps the request bag for a JSON body whenever the type
 * contains /json or +json, parameters included) and league's PSR bridge
 * (which decodes application/json and application/x-json). The token,
 * revocation and introspection endpoints take nothing else (RFC 6749
 * 4.1.3, RFC 7009 2.1, RFC 7662 2.1; RequireFormBody), so their rate
 * limits read what the code they guard reads.
 *
 * @internal
 */
final class FormBody
{
    private const array TYPES = ['application/x-www-form-urlencoded', 'multipart/form-data'];

    public static function is(Request $request): bool
    {
        $type = strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));

        return in_array($type, self::TYPES, true) && ! $request->isJson();
    }
}
