<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * PHPStan's cache in the system temp folder is shared by every checkout on the
 * machine, so runs in two worktrees at once fail spuriously.
 */
class PhpstanConfigTest extends TestCase
{
    public function test_each_checkout_keeps_its_own_ignored_cache()
    {
        $output = Process::path(base_path())
            ->run(['vendor/bin/phpstan', 'dump-parameters', '--json', '--no-ansi'])
            ->throw()
            ->output();
        $tmpDir = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['tmpDir'];

        $this->assertStringStartsWith(base_path().DIRECTORY_SEPARATOR, $tmpDir);
        $this->assertContains('/'.Str::after($tmpDir, base_path().DIRECTORY_SEPARATOR), file(base_path('.gitignore'), FILE_IGNORE_NEW_LINES));
    }
}
