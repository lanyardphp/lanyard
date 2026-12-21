#!/usr/bin/env bash
# Gets the connector ready for the OpenID conformance suite's SSF receiver
# plan (CAEP interop profile), push, against its SET-handling modules: writes
# the plan config to conformance/build/ssf/, plus build/ssf/plans: the
# arguments for the suite's scripts/run-test-plan.py, and sets up the relying
# party (conformance/rp/setup.sh) with the suite's emulated transmitter as its
# issuer. conformance/ssf/receiver.ts makes the stream for each module.
#
# Usage: CONFORMANCE_CA_BUNDLE=/path/to/bundle.pem conformance/ssf/setup.sh
set -euo pipefail
repo=$(cd "$(dirname "$0")/../.." && pwd)
cd "$repo"

suite="${CONFORMANCE_SERVER:-https://localhost.emobix.co.uk:8443/}"
suite="${suite%/}"

build="$repo/conformance/build/ssf"
mkdir -p "$build"
sed -e "s#{SUITE}#$suite#g" conformance/ssf/plans/receiver.json > "$build/receiver.json"
# The receiver modules about SET handling; the stream-management ones need the
# connector to manage its own stream (conformance/ssf/not-run.md).
receiver_modules=openid-ssf-receiver-stream-caep-interop,openid-ssf-receiver-stream-supported-events,openid-ssf-receiver-invalid-set-rejection,openid-ssf-receiver-redelivered-set,openid-ssf-receiver-verification-behind-queued-events,openid-ssf-receiver-unsolicited-stream-verification
cat > "$build/plans" <<PLANS
openid-ssf-receiver-caep-test-plan[ssf_delivery_mode=push][ssf_auth_mode=static]:$receiver_modules $build/receiver.json
PLANS

# The connector as receiver: the relying party with the emulated transmitter
# (no trailing slash: the connector finds its ssf-configuration under it).
CONFORMANCE_RP_ISSUER="$suite/test/a/lanyard-ssf-rx" conformance/rp/setup.sh

echo "Ready for the conformance suite's SSF receiver plan at $suite: plans in $build/plans"
