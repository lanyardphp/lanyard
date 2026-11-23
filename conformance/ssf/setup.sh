#!/usr/bin/env bash
# Gets this IdP ready for the OpenID conformance suite's SSF transmitter plan
# (CAEP interop profile), once for push and once for poll: registers a client
# credentials client per delivery method with ssf.read and ssf.manage under a
# new secret (the suite makes its own stream through the management API; the
# redirect URI is for conformance/ssf/trigger.ts, which signs someone in), and
# writes the plan configs to conformance/build/ssf/, plus build/ssf/plans: the
# arguments for the suite's scripts/run-test-plan.py. For the receiver plan it
# sets up the relying party (conformance/rp/setup.sh) with the suite's emulated
# transmitter as its issuer.
# With CONFORMANCE_CA_BUNDLE set (a CA file the suite's certificate chains
# to), it becomes LANYARD_CA_BUNDLE, so pushes reach the suite with TLS
# verified, as conformance/setup.sh does.
#
# Usage: CONFORMANCE_CA_BUNDLE=/path/to/bundle.pem conformance/ssf/setup.sh
set -euo pipefail
repo=$(cd "$(dirname "$0")/../.." && pwd)
cd "$repo"

if [[ "$(php artisan tinker --execute 'echo app()->environment();')" == production ]]; then
    echo "Refusing to register the conformance suite's clients in production." >&2
    exit 1
fi

suite="${CONFORMANCE_SERVER:-https://localhost.emobix.co.uk:8443/}"
suite="${suite%/}"
issuer="$(php artisan tinker --execute 'echo config("lanyard.issuer");')"
origin="$(printf '%s' "$issuer" | sed -E 's#^(https?://[^/]+).*$#\1#')"
issuer_path="${issuer#"$origin"}"
secret="$(openssl rand -hex 32)"

for mode in push poll; do
    id=019a9a00-0000-7000-8000-0000000c004$([[ $mode == push ]] && echo 1 || echo 2)
    php artisan lanyard:client "Conformance suite (SSF $mode)" --id="$id" --secret="$secret" --client-credentials \
        --scope=openid --scope=ssf.read --scope=ssf.manage \
        --redirect-uri="$suite/lanyard-ssf/callback" --access=everyone --no-interaction
done

build="$repo/conformance/build/ssf"
mkdir -p "$build"
for plan in "$repo"/conformance/ssf/plans/*.json; do
    sed -e "s#{ISSUER}#$issuer#g" -e "s#{ORIGIN}#$origin#g" -e "s#{ISSUER_PATH}#$issuer_path#g" -e "s#{CLIENT_SECRET}#$secret#g" \
        -e "s#{SUITE}#$suite#g" "$plan" > "$build/$(basename "$plan")"
done
# The receiver modules about SET handling; the stream-management ones need the
# connector to manage its own stream (conformance/ssf/not-run.md).
receiver_modules=openid-ssf-receiver-stream-caep-interop,openid-ssf-receiver-stream-supported-events,openid-ssf-receiver-invalid-set-rejection,openid-ssf-receiver-redelivered-set,openid-ssf-receiver-verification-behind-queued-events,openid-ssf-receiver-unsolicited-stream-verification
variants='[ssf_auth_mode=dynamic][client_registration=static_client][server_metadata=discovery][client_auth_type=client_secret_basic][ssf_server_metadata=discovery]'
cat > "$build/plans" <<PLANS
openid-ssf-transmitter-caep-test-plan[ssf_delivery_mode=push]$variants $build/transmitter-push.json
openid-ssf-transmitter-caep-test-plan[ssf_delivery_mode=poll]$variants $build/transmitter-poll.json
openid-ssf-receiver-caep-test-plan[ssf_delivery_mode=push][ssf_auth_mode=static]:$receiver_modules $build/receiver.json
PLANS

if [[ -n "${CONFORMANCE_CA_BUNDLE:-}" ]]; then
    grep -q '^LANYARD_CA_BUNDLE=' .env || echo 'LANYARD_CA_BUNDLE=' >> .env
    perl -pi -e 's/^LANYARD_CA_BUNDLE=.*/LANYARD_CA_BUNDLE=$ENV{CONFORMANCE_CA_BUNDLE}/' .env
fi

# The connector as receiver: the relying party with the emulated transmitter
# (no trailing slash: the connector finds its ssf-configuration under it).
CONFORMANCE_RP_ISSUER="$suite/test/a/lanyard-ssf-rx" conformance/rp/setup.sh

echo "Ready for the conformance suite's SSF plans at $suite: plans in $build/plans"
