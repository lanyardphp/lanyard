<?php

namespace Lanyard\Clients;

use Illuminate\Database\Eloquent\Builder;
use Lanyard\Models\Client;

/**
 * What sort of client one is, for listing them (Clients::all()): every
 * client is of exactly one. A retired one is retired whatever it was.
 */
enum ClientKind: string
{
    /** It has a secret. */
    case Confidential = 'confidential';

    /** An operator's client without a secret, which always uses PKCE. */
    case Public = 'public';

    /** Known by the metadata document its ID is the URL of (MetadataDocuments). */
    case MetadataDocument = 'metadata-document';

    /** Retired (Clients::retire()) or otherwise revoked. */
    case Retired = 'retired';

    public static function of(Client $client): self
    {
        return match (true) {
            $client->revoked => self::Retired,
            $client->metadata_document => self::MetadataDocument,
            $client->confidential() => self::Confidential,
            default => self::Public,
        };
    }

    /** @param  Builder<Client>  $clients */
    public function narrow(Builder $clients): void
    {
        match ($this) {
            self::Confidential => $clients->where('revoked', false)->whereNotNull('secret'),
            self::Public => $clients->where('revoked', false)->where('metadata_document', false)->whereNull('secret'),
            self::MetadataDocument => $clients->where('revoked', false)->where('metadata_document', true),
            self::Retired => $clients->where('revoked', true),
        };
    }
}
