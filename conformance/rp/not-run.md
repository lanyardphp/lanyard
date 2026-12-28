# Relying-party modules not run

`bin/ci/conformance rp` runs Config RP (`oidcc-client-config-certification-test-plan`, release-v5.3.4) with the modules in `setup.sh`'s `config_modules`. The plan has three more:

| Module | Why it isn't run |
| --- | --- |
| `oidcc-client-test-discovery-jwks-uri-keys` | The module ends as soon as the relying party has read the discovery document and the keys at its `jwks_uri` (`OIDCCClientTestDiscoveryJwksUriKeys::finishTestIfAllRequestsAreReceived`), which the connector does to check the ID token. The connector then asks userinfo for the claims, as every sign-in does, from its own server, where `bridge.ts` can't stop a late request the way it stops the browser's. The module has already ended, so the suite fails it (`Illegal test state change: FINISHED -> RUNNING`) and answers userinfo 400, every time. Whether `run-test-plan.py` sees that failure depends on milliseconds, since it reads the module's log as soon as the module ends: GitHub's runners have seen it every time so far. No baseline can match that, since an expected failure that doesn't happen fails the run too. |
| `oidcc-client-test-signing-key-rotation` | `run-test-plan.py` runs it for no relying party (its `ignored_modules`, [conformance-suite issue 837](https://gitlab.com/openid/conformance-suite/-/issues/837)), and `config_modules` leaves it out too, since a list of modules takes that list's place. |
| `oidcc-client-test-signing-key-rotation-just-before-signing` | The same. |

The connector checks the ID token before it asks userinfo, and it stays that way: the suite's invalid-ID-token modules (`oidcc-client-test-invalid-iss`, `oidcc-client-test-invalid-aud`, `oidcc-client-test-nonce-invalid` and the rest) fail a relying party that asks userinfo after an ID token it should refuse. The other modules still have the connector read the keys at the `jwks_uri` the discovery document names.

Run `oidcc-client-test-discovery-jwks-uri-keys` again once the suite waits for the userinfo request in it, or lets a late one through the way `AbstractOIDCCClientTest::handleHttp` lets a late request for the keys through.
