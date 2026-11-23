# SSF receiver modules not run

`bin/ci/conformance ssf` runs the receiver plan (`openid-ssf-receiver-caep-test-plan`, push, static token, release-v5.3.4) against the connector with only the modules about SET handling (`setup.sh`'s `receiver_modules`). Every receiver module waits for the receiver to make its own stream; the connector doesn't manage streams (phase 5: no connector stream management), so `receiver.ts` makes one for it the same way each time: create, read, status, verify, delete once the module goes quiet.

The modules below test how the receiver manages its stream, which `receiver.ts` would only fake, so they aren't run:

| Module | What it needs from the receiver |
| --- | --- |
| `openid-ssf-receiver-stream-create-delete` | create and delete a stream on its own |
| `openid-ssf-receiver-stream-verification` | ask for verification and check the `state` it gets back |
| `openid-ssf-receiver-stream-issuer-mismatch` | refuse a transmitter whose `issuer` doesn't match, before making a stream |
| `openid-ssf-receiver-verification-wrong-state` | notice a verification event with the wrong `state` |
| `openid-ssf-receiver-verification-wrong-subject` | notice a verification event with the wrong subject |
| `openid-ssf-receiver-access-token-expiry` | get a new access token for the management API when it expires |

Run them once the connector manages its own stream.
