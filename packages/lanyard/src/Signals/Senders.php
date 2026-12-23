<?php

namespace Lanyard\Signals;

use Closure;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Contracts\Validation\Factory;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;
use Lanyard\Events\ProviderChanged;
use Lanyard\Models\Client;
use Lanyard\Models\SignalSender;
use Lanyard\Security\HttpsRequirement;
use Lanyard\Security\HttpsUrl;

/**
 * Who may send the IdP security event tokens,
 * registered by an operator (lanyard:signal-sender) or the host's code: each
 * by the iss its SETs carry, with its public keys (a JWKS at an https URI,
 * or inline), the event types it may send (none until listed), and how it
 * names people. An app sender is bound to its client and names people by
 * their sub at that client (iss_sub); a security vendor's names nobody
 * unless it's allowed email addresses. With none registered, every SET is
 * refused.
 */
final readonly class Senders
{
    /** The settings a sender has, each one a save() may change. */
    public const array SETTINGS = ['jwks_uri', 'jwks', 'event_types', 'client_id', 'email_subjects'];

    /** @internal the container builds it */
    public function __construct(private Factory $validation, private HttpsRequirement $https, private Dispatcher $events) {}

    /**
     * Register the sender with this issuer, or change the one registered,
     * so a setup script can run again: each setting given replaces its own,
     * and the rest stay as they are (a new sender has no keys, sends no
     * event types, is bound to no client and names nobody by email). A JWKS
     * URI and an inline JWKS replace each other. The result is checked whole.
     *
     * @param  array{jwks_uri?: string|null, jwks?: string|null, event_types?: list<string>, client_id?: string|null, email_subjects?: bool}  $settings
     * @param  string|null  $actorId  who saved it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException
     */
    public function save(string $issuer, array $settings, ?string $actorId = null): SignalSender
    {
        $this->checkGiven($issuer, $settings);

        $sender = SignalSender::query()->firstWhere('issuer', $issuer) ?? (new SignalSender)->forceFill(['issuer' => $issuer, 'event_types' => [], 'email_subjects' => false]);
        $sender->forceFill(array_intersect_key($settings, array_flip(self::SETTINGS)));

        if (isset($settings['jwks_uri'])) {
            $sender->jwks = null;
        }

        if (isset($settings['jwks'])) {
            $sender->jwks_uri = null;
            $sender->jwks = json_encode(SenderKeys::decode($settings['jwks']), JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES);
        }

        $this->checkWhole($sender);
        $sender->save();
        $this->events->dispatch(new ProviderChanged(ProviderChanged::SIGNAL_SENDER_SAVED, $sender->client_id, $actorId, [
            'issuer' => $issuer,
            'settings' => array_keys(array_intersect_key($settings, array_flip(self::SETTINGS))),
        ]));

        return $sender;
    }

    /** @throws ValidationException when no sender has the issuer */
    public function named(string $issuer): SignalSender
    {
        return SignalSender::query()->firstWhere('issuer', $issuer)
            ?? throw ValidationException::withMessages(['issuer' => "No signal sender has the issuer \"{$issuer}\" (issuer)."]);
    }

    /**
     * Its SETs are refused from now on.
     *
     * @param  string|null  $actorId  who removed it: a person's ID, or null for an operator or the host's code
     *
     * @throws ValidationException when no sender has the issuer
     */
    public function remove(string $issuer, ?string $actorId = null): void
    {
        $sender = $this->named($issuer);
        $sender->delete();
        $this->events->dispatch(new ProviderChanged(ProviderChanged::SIGNAL_SENDER_REMOVED, $sender->client_id, $actorId, ['issuer' => $issuer]));
    }

    /** @return Collection<int, SignalSender> by issuer, each with its client */
    public function all(): Collection
    {
        return SignalSender::query()->with('client')->orderBy('issuer')->get();
    }

    /**
     * @param  array<string, mixed>  $settings
     *
     * @throws ValidationException
     */
    private function checkGiven(string $issuer, array $settings): void
    {
        $this->validation->make(['issuer' => $issuer, ...$settings], [
            'issuer' => ['required', 'string', 'max:255'],
            'jwks_uri' => ['nullable', 'prohibits:jwks', 'string', 'max:2048', 'url:https,http', new HttpsUrl($this->https->applies())],
            'jwks' => ['nullable', 'string', 'max:'.SenderKeys::MAX_BYTES, self::holdsKeys(...)],
            'event_types' => ['array', 'list'],
            'event_types.*' => ['required', 'string', 'max:255', 'distinct'],
            'client_id' => ['nullable', 'string', self::isLiveClient(...)],
            'email_subjects' => ['boolean'],
        ], [
            'issuer' => 'A sender\'s issuer (issuer) is the iss its SETs carry, at most 255 characters.',
            'jwks_uri.prohibits' => 'Give a sender\'s keys one way: at a URI (jwks_uri) or inline (jwks).',
            'jwks_uri' => 'A sender\'s JWKS URI (jwks_uri) is an https URL of at most 2048 characters.',
            'jwks.max' => 'An inline JWKS (jwks) is at most '.SenderKeys::MAX_BYTES.' bytes.',
            'event_types.*' => 'Each event type (event_types) is named once, by its URI of at most 255 characters.',
        ])->validate();
    }

    /** @throws ValidationException */
    private function checkWhole(SignalSender $sender): void
    {
        $this->validation->make($sender->only(['jwks_uri', 'jwks', 'client_id', 'email_subjects']), [
            'jwks_uri' => ['required_without:jwks'],
            'email_subjects' => [$sender->client_id === null ? 'boolean' : 'declined'],
        ], [
            'jwks_uri.required_without' => "Give the keys of signal sender \"{$sender->issuer}\": a JWKS URI (jwks_uri) or an inline JWKS (jwks).",
            'email_subjects.declined' => 'An app sender, bound to a client (client_id), names people by their sub at that client; only a security vendor\'s may name them by email (email_subjects).',
        ])->validate();
    }

    /** @param  Closure(string): void  $fail */
    private static function holdsKeys(string $attribute, mixed $value, Closure $fail): void
    {
        try {
            $keys = SenderKeys::keys(SenderKeys::decode((string) $value));
        } catch (UnusableJwks $unusable) {
            $fail("The inline JWKS (jwks) can't be used: {$unusable->getMessage()}");

            return;
        }

        if ($keys === []) {
            $fail('The inline JWKS (jwks) holds no key Lanyard verifies SETs with: an RSA key (RS256) or an EC P-256 key (ES256).');
        }
    }

    /** @param  Closure(string): void  $fail */
    private static function isLiveClient(string $attribute, mixed $value, Closure $fail): void
    {
        if (! Client::query()->notRevoked()->whereKey($value)->exists()) {
            $fail("There is no client \"{$value}\" that isn't revoked (client_id).");
        }
    }
}
