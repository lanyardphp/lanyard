# Relying-party modules not run

`bin/ci/conformance rp` runs Config RP (`oidcc-client-config-certification-test-plan`, release-v5.3.4) with every module but one (`setup.sh`'s `config_modules`):

| Module | Why it isn't run |
| --- | --- |
| `oidcc-client-test-discovery-jwks-uri-keys` | The module ends as soon as the relying party has read the discovery document and the keys at its `jwks_uri`, which the connector does to check the ID token. The connector then asks userinfo for the claims, as every sign-in does. The module has already ended, and whether the suite records that request against it as a failure (`Illegal test state change: FINISHED -> RUNNING`) or answers it without a record depends on milliseconds: GitHub's runners record one, every time so far, and a slower machine didn't. Either way the sign-in fails. The suite's run then can't match a baseline, since an expected failure that doesn't happen fails the run too. |

The connector checks the ID token before it asks userinfo, and it stays that way: the suite's invalid-ID-token modules (`oidcc-client-test-invalid-sig-rs256` and the rest) fail a relying party that asks userinfo after an ID token it should refuse. Every other module still has the connector read the keys at the `jwks_uri` the discovery document names.

Run the module again once the suite waits for the userinfo request in it, as its code flow does in every other module (`AbstractOIDCCClientTest::finishTestIfAllRequestsAreReceived`).
