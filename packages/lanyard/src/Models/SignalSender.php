<?php

namespace Lanyard\Models;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Lanyard\Lanyard;

/**
 * Someone the IdP takes security event tokens from (Lanyard\Signals\Senders).
 *
 * @property int $id
 * @property string $issuer the iss its SETs carry
 * @property string|null $client_id the client an app sender is bound to; null for a security vendor
 * @property string|null $jwks_uri where its public keys are published, or null when they're inline
 * @property string|null $jwks its public keys, a JWKS in JSON, or null when they're at jwks_uri
 * @property list<string> $event_types the event types it may send
 * @property bool $email_subjects whether a vendor sender may name people by email address
 * @property CarbonInterface|null $created_at
 * @property CarbonInterface|null $updated_at
 * @property-read Client|null $client
 */
class SignalSender extends Model
{
    public function getTable(): string
    {
        return Lanyard::table('signal_senders');
    }

    /** @return array<string, string> */
    protected function casts(): array
    {
        return [
            'event_types' => 'array',
            'email_subjects' => 'boolean',
        ];
    }

    /** @return BelongsTo<Client, $this> */
    public function client(): BelongsTo
    {
        return $this->belongsTo(Client::class);
    }
}
