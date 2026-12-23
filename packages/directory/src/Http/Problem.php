<?php

namespace Lanyard\Directory\Http;

use Illuminate\Contracts\Validation\Validator;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * The directory's own refusals as RFC 9457 problem details, answered here
 * rather than by the host's exception handler, which may send a client
 * that didn't ask for JSON a redirect or an HTML page. Each is about:blank:
 * its status says what went wrong. A token that's missing, invalid or
 * short of a scope is refused by Lanyard's bearer middleware, as RFC 6750
 * says, before any of these.
 *
 * @internal
 */
final class Problem
{
    /** 422, with each invalid field, its first failed rule as a code, and that rule's message. */
    public static function invalid(Validator $validator): JsonResponse
    {
        $errors = collect($validator->failed())->map(fn (array $rules, string $field) => [
            'field' => $field,
            'code' => Str::snake(class_basename((string) array_key_first($rules))),
            'detail' => $validator->errors()->first($field),
        ])->values();

        return self::response(422, [
            'detail' => "The request has {$errors->count()} invalid ".Str::plural('field', $errors->count()).'.',
            'errors' => $errors->all(),
        ]);
    }

    /** @param  array<string, int|string>  $headers  the rate limiter's, Retry-After among them */
    public static function tooManyRequests(array $headers): JsonResponse
    {
        return self::response(429, [
            'detail' => "This client made too many directory requests. Try again in {$headers['Retry-After']} seconds.",
        ], $headers);
    }

    /**
     * @param  array<string, mixed>  $members
     * @param  array<string, int|string>  $headers
     */
    private static function response(int $status, array $members, array $headers = []): JsonResponse
    {
        return new JsonResponse(
            ['type' => 'about:blank', 'title' => Response::$statusTexts[$status], 'status' => $status, ...$members],
            $status,
            [...$headers, 'Content-Type' => 'application/problem+json'],
        );
    }
}
