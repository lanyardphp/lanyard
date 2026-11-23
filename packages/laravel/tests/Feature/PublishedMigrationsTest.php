<?php

namespace Lanyard\Laravel\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Lanyard\Laravel\Tests\TestCase;
use Orchestra\Testbench\Attributes\ResetRefreshDatabaseState;

/**
 * A host that runs its own copies of this adapter's migrations
 * (lanyard-laravel.run_migrations false), published into a database folder
 * of its own. Migrated afresh before and after, since the class starts
 * without the adapter's table.
 */
#[ResetRefreshDatabaseState]
final class PublishedMigrationsTest extends TestCase
{
    private const string MIGRATIONS = __DIR__.'/../../database/migrations';

    private const string TABLE = 'lanyard_host_sessions';

    private string $databasePath;

    public function test_with_run_migrations_off_only_the_published_copies_build_the_adapters_table(): void
    {
        $this->assertFalse(Schema::hasTable(self::TABLE), "migrate ran none of the adapter's migrations.");
        $this->assertSame([], array_intersect($this->migrationNames(self::MIGRATIONS), DB::table('migrations')->pluck('migration')->all()));

        $this->assertSame(0, Artisan::call('vendor:publish', ['--tag' => 'lanyard-laravel-migrations']), Artisan::output());
        $this->assertSame($this->migrationNames(self::MIGRATIONS), $this->migrationNames("{$this->databasePath}/migrations"), "Each copy keeps its migration's name.");

        $this->assertSame(0, Artisan::call('migrate'), Artisan::output());
        $fromCopies = $this->schema();
        $this->assertSame(0, Artisan::call('migrate:rollback'), Artisan::output());
        $this->assertFalse(Schema::hasTable(self::TABLE), 'Each copy drops its own table.');
        $this->assertSame(0, Artisan::call('migrate', ['--path' => self::MIGRATIONS, '--realpath' => true]), Artisan::output());

        $this->assertNotSame([], $fromCopies['columns']);
        $this->assertSame($this->schema(), $fromCopies, "The copies build the table the adapter's own migrations build.");
    }

    protected function defineEnvironment($app): void
    {
        parent::defineEnvironment($app);

        $app['config']->set('lanyard-laravel.run_migrations', false);
        $app->useDatabasePath($this->databasePath = sys_get_temp_dir().'/lanyard-laravel-host-'.Str::random(8));
        $this->beforeApplicationDestroyed(function (): void {
            File::deleteDirectory($this->databasePath);
        });
    }

    /** @return array<int, string> */
    private function migrationNames(string $folder): array
    {
        return array_map(fn (string $file) => basename($file, '.php'), File::glob("{$folder}/*.php"));
    }

    /** @return array<string, mixed> the adapter's table with its columns and indexes */
    private function schema(): array
    {
        return [
            'columns' => Schema::getColumns(self::TABLE),
            'indexes' => collect(Schema::getIndexes(self::TABLE))->sortBy('name')->values()->all(),
        ];
    }
}
