<?php

namespace Lanyard\Connect\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lanyard\Connect\Tests\TestCase;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * An app that runs its own copies of the connector's migrations
 * (lanyard-connect.run_migrations false), published into a database folder
 * of its own. Migrated afresh before and after, since the class starts
 * without the connector's tables.
 */
#[ResetRefreshDatabaseState]
final class PublishedMigrationsTest extends TestCase
{
    private const string MIGRATIONS = __DIR__.'/../../database/migrations';

    private const array TABLES = ['sso_identities', 'sso_sessions'];

    private string $databasePath;

    public function test_with_run_migrations_off_only_the_published_copies_build_the_connectors_tables(): void
    {
        $this->assertSame([], $this->connectorTables(), "migrate ran none of the connector's migrations.");
        $this->assertSame([], array_intersect($this->migrationNames(self::MIGRATIONS), DB::table('migrations')->pluck('migration')->all()));

        $this->assertSame(0, Artisan::call('vendor:publish', ['--tag' => 'lanyard-connect-migrations']), Artisan::output());
        $this->assertSame($this->migrationNames(self::MIGRATIONS), $this->migrationNames("{$this->databasePath}/migrations"), "Each copy keeps its migration's name.");

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $fromCopies = $this->schema();
        $this->assertSame(0, Artisan::call('migrate:rollback'), Artisan::output());
        $this->assertSame([], $this->connectorTables(), 'Each copy drops its own table.');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true]), Artisan::output());

        $this->assertSame(self::TABLES, array_keys($fromCopies));
        $this->assertSame($this->schema(), $fromCopies, "The copies build the tables the connector's own migrations build.");
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-connect.run_migrations', false);
        $app->useDatabasePath($this->databasePath = sys_get_temp_dir().'/lanyard-connect-app-'.Str::random(8));
        $this->beforeApplicationDestroyed(function (): void {
            File::deleteDirectory($this->databasePath);
        });
    }

    /** @return array<int, string> */
    private function connectorTables(): array
    {
        return array_values(array_intersect(self::TABLES, Schema::getTableListing(schemaQualified: false)));
    }

    /** @return array<int, string> */
    private function migrationNames(string $folder): array
    {
        return array_map(fn (string $file) => basename($file, '.php'), File::glob("{$folder}/*.php"));
    }

    /** @return array<string, array<string, mixed>> each of the connector's tables with its columns and indexes */
    private function schema(): array
    {
        return collect($this->connectorTables())->mapWithKeys(fn (string $table) => [$table => [
            'columns' => Schema::getColumns($table),
            'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
        ]])->all();
    }
}
