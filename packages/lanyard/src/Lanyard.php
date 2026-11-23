<?php

namespace Lanyard;

/**
 * Where Lanyard's Eloquent models and migration find their tables: every
 * table's name carries the configured prefix (lanyard.table_prefix).
 *
 * The one piece of static state in Lanyard, because nothing can inject a
 * model or a migration: LanyardServiceProvider sets it once at boot, from the
 * same Tables every service injects. Safe in a long-lived process (Octane, a
 * queue worker), since config doesn't change between requests. Services use
 * Tables, never this.
 */
final class Lanyard
{
    private static string $tablePrefix = 'lanyard_';

    /** Called by LanyardServiceProvider at boot; nothing else should. */
    public static function useTablePrefix(string $prefix): void
    {
        self::$tablePrefix = $prefix;
    }

    public static function table(string $name): string
    {
        return self::$tablePrefix.$name;
    }
}
