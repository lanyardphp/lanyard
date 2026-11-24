<?php

use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;

// PHPStan's cache in the system temp folder is shared by every checkout on the
// machine, so runs in two worktrees at once fail spuriously.
test('each checkout keeps its own ignored PHPStan cache', function () {
    $output = Process::path(base_path())
        ->run(['vendor/bin/phpstan', 'dump-parameters', '--json', '--no-ansi'])
        ->throw()
        ->output();
    $tmpDir = json_decode($output, true, flags: JSON_THROW_ON_ERROR)['tmpDir'];

    expect($tmpDir)->toStartWith(base_path().DIRECTORY_SEPARATOR)
        ->and(file(base_path('.gitignore'), FILE_IGNORE_NEW_LINES))->toContain('/'.Str::after($tmpDir, base_path().DIRECTORY_SEPARATOR));
});
