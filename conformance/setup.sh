#!/usr/bin/env bash
# Gets this IdP ready for the OpenID conformance suite's OP plans: registers
# the suite's clients (without PKCE, which they rarely send, and with refresh
# tokens, for oidcc-refresh-token) under a new secret, seeds the accounts the
# bridge signs in as (conformance/accounts.json), lets them alone use the
# clients through the conformance group, and writes the plan configs with
# that secret to conformance/build/, plus build/plans: the arguments for the
# suite's scripts/run-test-plan.py.
# bin/sso-demo wipes the database and resets LANYARD_CA_BUNDLE, so run this
# after it. With CONFORMANCE_CA_BUNDLE set (a CA file the suite's certificate
# chains to, plus any CA the demo apps need), it becomes LANYARD_CA_BUNDLE, so
# back-channel logout tokens reach the suite with TLS verified. With
# CONFORMANCE_APP set to another app with Lanyard (bin/ci/conformance laravel:
# the Breeze app), it gets that app ready instead, with the seeder of its own.
#
# Usage: CONFORMANCE_CA_BUNDLE=/path/to/bundle.pem conformance/setup.sh
set -euo pipefail
repo=$(cd "$(dirname "$0")/.." && pwd)
cd "${CONFORMANCE_APP:-$repo}"

if [[ "$(php artisan tinker --execute 'echo app()->environment();')" == production ]]; then
    echo "Refusing to register the conformance suite's clients in production." >&2
    exit 1
fi

suite="${CONFORMANCE_SERVER:-https://localhost.emobix.co.uk:8443/}"
suite="${suite%/}"
issuer="$(php artisan tinker --execute 'echo config("lanyard.issuer");')"
secret="$(openssl rand -hex 32)"
clients=()

register() {
    local alias="$1" id="$2"
    shift 2
    clients+=("$id")
    php artisan lanyard:client "Conformance suite ($alias)" --id="$id" --secret="$secret" --pkce-optional --refresh-tokens \
        --scope=openid --scope=email --scope=profile \
        --redirect-uri="$suite/test/a/$alias/callback" "$@"
}

register lanyard-basic 019a9a00-0000-7000-8000-0000000c0011
register lanyard-basic 019a9a00-0000-7000-8000-0000000c0012
register lanyard-basic 019a9a00-0000-7000-8000-0000000c0013
register lanyard-rp-logout 019a9a00-0000-7000-8000-0000000c0021 \
    --post-logout-redirect-uri="$suite/test/a/lanyard-rp-logout/post_logout_redirect"
register lanyard-backchannel 019a9a00-0000-7000-8000-0000000c0031 \
    --post-logout-redirect-uri="$suite/test/a/lanyard-backchannel/post_logout_redirect" \
    --backchannel-logout-uri="$suite/test/a/lanyard-backchannel/backchannel_logout"

# The accounts conformance/bridge.ts signs in as, one per IdP session.
php artisan db:seed --class=ConformanceSeeder --force --no-interaction

# Only they may use the suite's clients: the conformance group, with every
# account in it. Last, as the members exist only once seeded, and so that a
# client that can't be registered is refused before anything touches the
# database (tests/Feature/ConformanceSetupTest.php).
php artisan lanyard:group create conformance --display-name='Conformance suite' --no-interaction
# shellcheck disable=SC2016 # PHP's variables, not the shell's
while read -r email; do
    php artisan lanyard:member add conformance "$email" --no-interaction
done < <(php -r 'foreach (json_decode(file_get_contents($argv[1]), true, flags: JSON_THROW_ON_ERROR) as $account) echo $account["email"], PHP_EOL;' "$repo/conformance/accounts.json")
for id in "${clients[@]}"; do
    php artisan lanyard:client-settings "$id" --access=conformance --no-interaction
done

build="$repo/conformance/build"
mkdir -p "$build"
for plan in "$repo"/conformance/plans/*.json; do
    sed -e "s#{ISSUER}#$issuer#g" -e "s#{CLIENT_SECRET}#$secret#g" "$plan" > "$build/$(basename "$plan")"
done
cat > "$build/plans" <<PLANS
oidcc-config-certification-test-plan $build/config.json
oidcc-basic-certification-test-plan[server_metadata=discovery][client_registration=static_client] $build/basic.json
oidcc-rp-initiated-logout-certification-test-plan[client_registration=static_client][response_type=code] $build/rp-initiated-logout.json
oidcc-backchannel-rp-initiated-logout-certification-test-plan[client_registration=static_client][response_type=code] $build/backchannel-logout.json
PLANS

if [[ -n "${CONFORMANCE_CA_BUNDLE:-}" ]]; then
    grep -q '^LANYARD_CA_BUNDLE=' .env || echo 'LANYARD_CA_BUNDLE=' >> .env
    perl -pi -e 's/^LANYARD_CA_BUNDLE=.*/LANYARD_CA_BUNDLE=$ENV{CONFORMANCE_CA_BUNDLE}/' .env
fi

echo "Ready for the conformance suite at $suite: plans in $build/plans"
