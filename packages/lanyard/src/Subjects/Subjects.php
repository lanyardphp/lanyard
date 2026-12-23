<?php

namespace Lanyard\Subjects;

use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\DatabaseManager;
use Lanyard\Access\Access;
use Lanyard\Admin\AdminRoles;
use Lanyard\Models\Client;
use Lanyard\Support\Base64Url;
use Lanyard\Tables;
use Psr\Clock\ClockInterface;
use RuntimeException;

/**
 * Subjects: who a person is to the clients of one sector. Each is 32 random
 * bytes stored per (sector, user), never worked out from the user or a
 * secret, so no two sectors can match people up by sub and no secret's
 * rotation changes one.
 */
final readonly class Subjects
{
    public function __construct(private DatabaseManager $db, private Tables $tables, private ClockInterface $clock, private Access $access, private AdminRoles $adminRoles) {}

    /**
     * The user's subject in the client's sector, made on their first sign in
     * there. Two sign ins at once agree on whichever was inserted first.
     */
    public function of(Client $client, Authenticatable $user): string
    {
        $subject = ['sector' => $client->subjectSector(), 'user_id' => self::userId($user)];
        $now = $this->clock->now();

        $this->db->table($this->tables->name('subjects'))->insertOrIgnore([
            ...$subject,
            'sub' => Base64Url::encode(random_bytes(32)),
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $sub = $this->db->table($this->tables->name('subjects'))->where($subject)->value('sub');

        return is_string($sub) ? $sub : throw new RuntimeException('The subject was neither stored nor found.');
    }

    /**
     * The user's subject in the client's sector (of()), with the two
     * recorded as signed in to each other: the grant, which the directory
     * looks people up by and forget() deletes. It holds the scopes this sign
     * in granted, in place of an earlier one's, so a narrower sign in
     * narrows what the directory tells the client.
     *
     * @param  list<string>  $scopes  those this sign in granted; none for a grant made without one
     */
    public function grant(Client $client, Authenticatable $user, array $scopes = []): string
    {
        $sub = $this->of($client, $user);
        $now = $this->clock->now();

        $this->db->table($this->tables->name('grants'))->upsert(
            [[
                'user_id' => self::userId($user),
                'client_id' => $client->id,
                'sub' => $sub,
                'scopes' => json_encode($scopes, JSON_THROW_ON_ERROR),
                'created_at' => $now,
                'updated_at' => $now,
            ]],
            ['user_id', 'client_id'],
            ['sub', 'scopes', 'updated_at'],
        );

        return $sub;
    }

    /** The user's subject in the client's sector if they have one yet, made by nothing: of() without its insert. */
    public function existing(Client $client, Authenticatable $user): ?string
    {
        $sub = $this->db->table($this->tables->name('subjects'))
            ->where(['sector' => $client->subjectSector(), 'user_id' => self::userId($user)])
            ->value('sub');

        return is_string($sub) ? $sub : null;
    }

    /** Whether the client knows the user by this subject. */
    public function matches(Client $client, Authenticatable $user, string $sub): bool
    {
        return $this->db->table($this->tables->name('subjects'))
            ->where(['sector' => $client->subjectSector(), 'user_id' => self::userId($user), 'sub' => $sub])
            ->exists();
    }

    /** Who signed in to the client under this subject (their grant), or null once they're forgotten. */
    public function userOf(string $clientId, string $sub): ?string
    {
        $userId = $this->db->table($this->tables->name('grants'))->where(['client_id' => $clientId, 'sub' => $sub])->value('user_id');

        return $userId === null ? null : (string) $userId;
    }

    /**
     * The user is gone: so is who they were to every client, every client
     * they had signed in to, their access and their place in access reviews
     * (Access::forget()) and their admin roles (AdminRoles::revokeAll()).
     */
    public function forget(string $userId): void
    {
        $this->db->transaction(function () use ($userId) {
            $this->db->table($this->tables->name('subjects'))->where('user_id', $userId)->delete();
            $this->db->table($this->tables->name('grants'))->where('user_id', $userId)->delete();
            $this->access->forget($userId);
            $this->adminRoles->revokeAll($userId, null);
        });
    }

    private static function userId(Authenticatable $user): string
    {
        return (string) $user->getAuthIdentifier();
    }
}
