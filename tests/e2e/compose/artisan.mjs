// `php artisan` in a repo of the compose environment, through its artisan
// service (artisan.php): node artisan.mjs <repo> <argument>...
const [repo, ...args] = process.argv.slice(2);

const response = await fetch('http://artisan:8080', {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify({ repo, arguments: args }),
});
const output = await response.text();

if (!response.ok) {
    process.stderr.write(output);
    process.exit(1);
}

process.stdout.write(output);
