#!/usr/bin/env bash
# A throwaway app for the browser tests: its own SQLite database (also for
# sessions and the cache), no queue, and mail written to the log, where the
# tests read the links it carries. Registration is open to anyone, which is
# what registration.spec.ts covers (the IdP's default, by invitation, is
# tests/Feature/Auth/InviteOnlyRegistrationTest.php's). The shell's CSP is
# enforced, as a host that turned it on serves it. Builds the assets,
# starts the database from scratch, then serves the app with PHP's own
# server, or with Octane when E2E_SERVER=octane. Playwright runs this.
set -euo pipefail
cd "$(dirname "$0")/../.."

export APP_ENV=e2e
database="$PWD/database/e2e.sqlite"

cat > .env.e2e <<ENV
APP_NAME="Keyring Example"
APP_ENV=e2e
APP_KEY=base64:$(head -c 32 /dev/urandom | base64)
LANYARD_SECRETS=e2e:$(head -c 32 /dev/urandom | base64)
APP_DEBUG=true
APP_URL=http://localhost:$PORT
DB_CONNECTION=sqlite
DB_DATABASE=$database
SESSION_DRIVER=database
CACHE_STORE=database
QUEUE_CONNECTION=sync
MAIL_MAILER=log
HASH_DRIVER=argon2id
ARGON_MEMORY=1024
ARGON_TIME=1
LOG_CHANNEL=single
OIDC_REGISTRATION=open
CSP_ENFORCE=true
ENV

# Never point the browser tests at a real database: ask the app itself.
actual=$(php artisan tinker --execute 'echo config("database.default")."|".config("database.connections.sqlite.database");')
if [[ "$actual" != "sqlite|$database" ]]; then
    echo "The e2e app would use '$actual', not $database. Stopping." >&2
    exit 1
fi

rm -f "$database" public/hot
touch "$database"
php artisan migrate --seed --force --no-interaction >/dev/null
npm run build >/dev/null

# One Octane worker unless told otherwise, so every request runs in the same
# long-lived app: the strictest test for state leaking from one person's
# request to the next. E2E_OCTANE_WORKERS runs several at once, and
# E2E_OCTANE_MAX_REQUESTS replaces each after that many requests.
if [[ "${E2E_SERVER:-php}" == octane ]]; then
    exec php artisan octane:frankenphp --host=localhost --port="$PORT" \
        --workers="${E2E_OCTANE_WORKERS:-1}" --max-requests="${E2E_OCTANE_MAX_REQUESTS:-1000}"
fi

# PHP's own server; Laravel's router script finds index.php in the working
# directory.
export PHP_CLI_SERVER_WORKERS=4
cd public
exec php -S "localhost:$PORT" ../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php
