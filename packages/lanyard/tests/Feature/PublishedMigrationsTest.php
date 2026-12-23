<?php

namespace Lanyard\Tests\Feature;

use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lanyard\Tests\TestCase;
use Orchestra\Testbench\Attributes\DefineEnvironment;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * A host that runs its own copies of Lanyard's migrations
 * (lanyard.run_migrations false), published into a database folder of its
 * own. Migrated afresh before and after, since the class starts without
 * Lanyard's tables. And, for the other side of the switch, a host that
 * leaves it on.
 */
#[ResetRefreshDatabaseState]
final class PublishedMigrationsTest extends TestCase
{
    private const string MIGRATIONS = __DIR__.'/../../database/migrations';

    private string $databasePath;

    public function test_with_run_migrations_off_only_the_published_copies_build_lanyards_tables(): void
    {
        $this->assertSame([], $this->lanyardTables(), "migrate ran none of Lanyard's migrations.");
        $this->assertSame([], array_intersect($this->migrationNames(self::MIGRATIONS), DB::table('migrations')->pluck('migration')->all()));

        $this->assertSame(0, Artisan::call('vendor:publish', ['--tag' => 'lanyard-migrations']), Artisan::output());
        $this->assertSame($this->migrationNames(self::MIGRATIONS), $this->migrationNames("{$this->databasePath}/migrations"), "Each copy keeps its migration's name.");

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $fromCopies = $this->schema();
        $this->assertSame(0, Artisan::call('migrate:rollback'), Artisan::output());
        $this->assertSame([], $this->lanyardTables(), 'Each copy drops its own table.');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true]), Artisan::output());

        $this->assertCount(25, $fromCopies);
        $this->assertSame($this->schema(), $fromCopies, "The copies build the tables Lanyard's own migrations build.");
    }

    #[DefineEnvironment('runningLanyardsMigrations')]
    public function test_with_run_migrations_on_migrate_runs_every_one_of_lanyards_migrations(): void
    {
        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());

        $this->assertSame([], array_diff($this->migrationNames(self::MIGRATIONS), DB::table('migrations')->pluck('migration')->all()));
        $this->assertCount(25, $this->lanyardTables());
    }

    /** On boot: Testbench runs defineEnvironment(), which turns the switch off, after this. */
    protected function runningLanyardsMigrations(Application $app): void
    {
        $app->booting(fn () => $app['config']->set('lanyard.run_migrations', true));
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard.run_migrations', false);
        $app->useDatabasePath($this->databasePath = sys_get_temp_dir().'/lanyard-host-'.Str::random(8));
        $this->beforeApplicationDestroyed(function (): void {
            File::deleteDirectory($this->databasePath);
        });
    }

    /** @return array<int, string> */
    private function lanyardTables(): array
    {
        return collect(Schema::getTableListing(schemaQualified: false))->filter(fn (string $table) => str_starts_with($table, 'lanyard_'))->values()->all();
    }

    /** @return array<int, string> */
    private function migrationNames(string $folder): array
    {
        return array_map(fn (string $file) => basename($file, '.php'), File::glob("{$folder}/*.php"));
    }

    /** @return array<string, array<string, mixed>> each of Lanyard's tables with its columns, indexes and foreign keys */
    private function schema(): array
    {
        return collect($this->lanyardTables())->mapWithKeys(fn (string $table) => [$table => [
            'columns' => Schema::getColumns($table),
            'indexes' => collect(Schema::getIndexes($table))->sortBy('name')->values()->all(),
            'foreign keys' => collect(Schema::getForeignKeys($table))->sortBy(fn (array $key) => implode(',', $key['columns']))->values()->all(),
        ]])->all();
    }
}
