<?php

// `php artisan` for the browser tests' container, which has no PHP:
// artisan.mjs posts {"repo": "test-relying-party", "arguments": [...]} and gets
// the output back. Served by the artisan service, reachable only inside the
// compose network.

// The browser in the Playwright container shares that network. A page can
// send a form or a "simple" cross-origin request, but never application/json
// without a CORS preflight, which this server doesn't answer.
if (($_SERVER['CONTENT_TYPE'] ?? '') !== 'application/json') {
    http_response_code(415);
    echo 'Send application/json.';

    return;
}

$request = json_decode((string) file_get_contents('php://input'), true);
$repo = $request['repo'] ?? null;
$arguments = $request['arguments'] ?? null;

$isListOfStrings = is_array($arguments) && array_is_list($arguments)
    && array_filter($arguments, fn ($argument) => ! is_string($argument)) === [];

// The apps under /src it may run artisan in: the demo's, or those
// ARTISAN_REPOS names, comma-separated (bin/ci/release-e2e's).
$repos = explode(',', getenv('ARTISAN_REPOS') ?: 'lanyard,test-relying-party');

if (! in_array($repo, $repos, true) || ! $isListOfStrings) {
    http_response_code(400);
    echo 'Send {"repo": one of '.implode(', ', $repos).', "arguments": [strings]}.';

    return;
}

$errors = tmpfile();
$process = proc_open(
    ['php', 'artisan', ...$arguments],
    [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => $errors],
    $pipes,
    "/src/{$repo}",
);
$output = stream_get_contents($pipes[1]);
$succeeded = proc_close($process) === 0;

header('Content-Type: text/plain; charset=utf-8');

if (! $succeeded) {
    http_response_code(500);
    rewind($errors);
    $output .= stream_get_contents($errors);
}

echo $output;
