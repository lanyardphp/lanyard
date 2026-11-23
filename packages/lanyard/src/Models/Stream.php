<?php

namespace Lanyard\Models;

use Illuminate\Database\Eloquent\Model;
use Lanyard\Lanyard;
use Lanyard\SecurityEvents\Streams;

/**
 * A client's SSF stream (SSF 1.0 section 8.1.1), one per client, made by an
 * operator or by the client through the management API
 * (Lanyard\SecurityEvents\Streams).
 *
 * @property non-empty-string $id the stream_id
 * @property string $client_id the receiver, and every SET's aud
 * @property string $delivery_method PUSH or POLL
 * @property string|null $endpoint_url push: where SETs are POSTed
 * @property string|null $authorization_header push: the header each POST carries, encrypted (Secrets::STREAM_AUTHORIZATION)
 * @property list<string> $events_requested
 * @property list<string> $events_delivered
 * @property string $subject_format COMPLEX or ISS_SUB
 * @property string $status ENABLED, PAUSED or DISABLED
 * @property string|null $status_reason
 * @property string $created_by OPERATOR or RECEIVER
 */
class Stream extends Model
{
    public const string PUSH = 'urn:ietf:rfc:8935';

    public const string POLL = 'urn:ietf:rfc:8936';

    /** The person and the session, as the Lanyard connector reads them. */
    public const string COMPLEX = 'complex';

    /** The person only, for receivers that take only the CAEP profile's simple subjects: a session's event becomes person-wide. */
    public const string ISS_SUB = 'iss_sub';

    public const string ENABLED = 'enabled';

    public const string PAUSED = 'paused';

    public const string DISABLED = 'disabled';

    public const string OPERATOR = 'operator';

    public const string RECEIVER = 'receiver';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $hidden = ['authorization_header'];

    protected $attributes = ['subject_format' => self::COMPLEX, 'status' => self::ENABLED];

    /** Whether the client is sent session-revoked: it has an enabled stream that delivers it. */
    public static function revokesSessionsAt(Client $client): bool
    {
        return self::query()->where(['client_id' => $client->id, 'status' => self::ENABLED])->get()
            ->contains(fn (self $stream) => in_array(Streams::SESSION_REVOKED, $stream->events_delivered, true));
    }

    public function getTable(): string
    {
        return Lanyard::table('streams');
    }

    protected function casts(): array
    {
        return [
            'events_requested' => 'array',
            'events_delivered' => 'array',
        ];
    }
}
