#!/usr/bin/env bash
# Gets the relying party (bin/ci/sso-app-path) ready for the OpenID conformance
# suite's RP plans, in the compose environment: its own env file,
# .env.conformance (the proxy serves it as lanyard-rp.test, with
# APP_ENV=conformance), with the suite's test alias as its issuer and a client
# made up for the run, and its own database. Writes the plan config with that
# client to conformance/build/rp/, plus build/rp/plans: the arguments for the
# suite's scripts/run-test-plan.py. The suite is any OpenID provider to the
# connector, so the relying party runs lanyard/connect's standard profile.
#
# CONFORMANCE_RP_ISSUER overrides the issuer (conformance/ssf/setup.sh: the
# suite's emulated SSF transmitter).
#
# Usage: CONFORMANCE_CA_BUNDLE=<CA the suite's certificate chains to> conformance/rp/setup.sh
set -euo pipefail
cd "$(dirname "$0")/../.."
app=$(bin/ci/sso-app-path)

suite="${CONFORMANCE_SERVER:-https://localhost.emobix.co.uk:8443/}"
rp=https://lanyard-rp.test
client_id=lanyard-connector
secret="$(openssl rand -hex 32)"

cat > "$app/.env.conformance" <<ENV
APP_NAME="Conformance RP"
APP_ENV=conformance
APP_KEY=base64:$(openssl rand -base64 32)
APP_DEBUG=true
APP_URL=$rp
DB_CONNECTION=sqlite
DB_DATABASE=$app/database/conformance.sqlite
SESSION_DRIVER=database
SESSION_COOKIE=sso_app_conformance_session
CACHE_STORE=database
QUEUE_CONNECTION=sync
OIDC_PROFILE=standard
OIDC_ISSUER=${CONFORMANCE_RP_ISSUER:-${suite%/}/test/a/lanyard-rp/}
OIDC_CLIENT_ID=$client_id
OIDC_CLIENT_SECRET=$secret
OIDC_CA_BUNDLE=${CONFORMANCE_CA_BUNDLE:?}
ENV
touch "$app/database/conformance.sqlite"
(cd "$app" && php artisan migrate --env=conformance --force --no-interaction)

build="$PWD/conformance/build/rp"
mkdir -p "$build"
sed -e "s#{RP}#$rp#g" -e "s#{CLIENT_ID}#$client_id#g" -e "s#{CLIENT_SECRET}#$secret#g" \
    conformance/rp/plans/connector.json > "$build/connector.json"
variants='[client_auth_type=client_secret_basic][response_mode=default][client_registration=static_client][request_type=plain_http_request]'
# Config RP without oidcc-client-test-discovery-jwks-uri-keys (not-run.md).
config_modules=oidcc-client-test-discovery-openid-config,oidcc-client-test-discovery-issuer-mismatch,oidcc-client-test-idtoken-sig-none
cat > "$build/plans" <<PLANS
oidcc-client-basic-certification-test-plan[client_registration=static_client][request_type=plain_http_request] $build/connector.json
oidcc-client-config-certification-test-plan$variants:$config_modules $build/connector.json
oidcc-client-rp-initiated-logout-rp-basic$variants $build/connector.json
oidcc-client-back-channel-logout-rp-basic$variants $build/connector.json
PLANS

echo "The relying party at $rp is ready for the conformance suite at $suite: plans in $build/plans"
