<?php

namespace Lanyard\Events;

use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;

/**
 * A change to the provider's own setup through its API: a client registered,
 * given a new secret or retired, or a setting of its changed that
 * AccessChanged doesn't cover (Clients, Resources), its security event stream set or removed (Streams), a signing
 * key rotated or revoked (SigningKeys), a signal sender saved or removed
 * (Senders). Dispatched once the change is committed, so one rolled back
 * says nothing. IDs, names and settings only, never a secret.
 */
final readonly class ProviderChanged implements ShouldDispatchAfterCommit
{
    public const string CLIENT_REGISTERED = 'client_registered';

    public const string CLIENT_SETTINGS_CHANGED = 'client_settings_changed';

    public const string CLIENT_SECRET_ROTATED = 'client_secret_rotated';

    public const string CLIENT_RETIRED = 'client_retired';

    public const string STREAM_SET = 'stream_set';

    public const string STREAM_REMOVED = 'stream_removed';

    public const string SIGNING_KEY_ROTATED = 'signing_key_rotated';

    public const string SIGNING_KEY_REVOKED = 'signing_key_revoked';

    public const string SIGNAL_SENDER_SAVED = 'signal_sender_saved';

    public const string SIGNAL_SENDER_REMOVED = 'signal_sender_removed';

    /**
     * @param  string  $change  one of the constants above
     * @param  string|null  $clientId  the client it's about (a sender's when it's bound to one); null for a signing key or a security vendor's sender
     * @param  string|null  $actorId  who made it: a person's ID, or null for an operator, the host's code or Lanyard itself (the scheduled rotation, a client managing its own stream)
     * @param  array<string, mixed>  $details  what changed: a registration's name, created and secret_changed; a new secret's previous_secret_until (when the one it replaced stops, null for at once); a retired client's name; a setting by name with its new value (initiate_login_uri, refresh_tokens, first_party, resources); a stream's delivery_method, endpoint_url and created_by, or its subject_format; a key's kid, retired_kid, next_kid, or for a revoked one its state and the promoted_kid and next_kid made in its place; a sender's issuer and the names of the settings saved
     */
    public function __construct(
        public string $change,
        public ?string $clientId,
        public ?string $actorId,
        public array $details,
    ) {}
}
