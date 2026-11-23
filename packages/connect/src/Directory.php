<?php

namespace Lanyard\Connect;

use Illuminate\Cache\DatabaseStore;
use Illuminate\Contracts\Cache\Factory as Caches;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Contracts\Encryption\Encrypter;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * Other people's names and email addresses, from a Lanyard IdP's directory
 * API. The IdP only answers for people who signed in to this app. This app
 * keeps none of it: lookups are cached for a few minutes, encrypted, and
 * expired entries are cleared out (the database cache store wouldn't).
 */
class Directory
{
    private const int MAX_BATCH = 50;

    public function __construct(
        private readonly OidcClient $oidc,
        private readonly Caches $caches,
        private readonly Encrypter $encrypter,
        private readonly Repository $config,
        private readonly ClockInterface $clock,
    ) {
        if (! $oidc->provider->profile->hasDirectory()) {
            throw ConnectMisconfigured::directoryNeedsLanyard($oidc->provider->name);
        }
    }

    /**
     * @param  array<string>  $subs  in any order, repeats allowed
     * @return array<string, array{sub: string, name: string, email: string}> by sub; people the IdP won't name are left out
     */
    public function people(array $subs): array
    {
        $subs = array_values(array_unique($subs));
        sort($subs);

        if ($subs === []) {
            return [];
        }

        $key = 'directory.'.hash('sha256', $this->oidc->provider->name.'|'.implode('|', $subs));
        $cache = $this->caches->store();

        try {
            $cached = $cache->get($key);

            if (is_string($cached)) {
                return $this->encrypter->decrypt($cached);
            }
        } catch (DecryptException) {
            // Written under another APP_KEY: fetch again.
        }

        $people = [];

        foreach (array_chunk($subs, self::MAX_BATCH) as $batch) {
            $response = $this->oidc->callApi('GET', $this->oidc->provider->directoryPath.'/users', ['sub' => $batch]);

            if (! $response->successful()) {
                throw new RuntimeException('The directory said '.$response->status().'.');
            }

            foreach ((array) $response->json('data') as $person) {
                $people[$person['sub']] = $person;
            }
        }

        $this->forgetExpired();
        $cache->put($key, $this->encrypter->encrypt($people), $this->oidc->provider->directoryCacheTtl);

        return $people;
    }

    /**
     * The database cache store only deletes an expired entry when its key is
     * read again, and a lookup's key changes whenever a member list does.
     */
    private function forgetExpired(): void
    {
        $store = $this->caches->store()->getStore();

        if ($store instanceof DatabaseStore) {
            $store->getConnection()->table($this->config->get('cache.stores.database.table') ?? 'cache')
                ->where('key', 'like', $store->getPrefix().'directory.%')
                ->where('expiration', '<=', $this->clock->now()->getTimestamp())
                ->delete();
        }
    }

    /** Have the IdP email an invitation. It answers the same whether or not the address has an account. */
    public function invite(string $email, string $inviteUrl): void
    {
        $response = $this->oidc->callApi('POST', $this->oidc->provider->directoryPath.'/invites', ['email' => $email, 'invite_url' => $inviteUrl]);

        if ($response->status() !== 202) {
            throw new RuntimeException('The IdP did not take the invitation: '.$response->status().'.');
        }
    }
}
