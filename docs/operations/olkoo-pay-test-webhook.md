# KURSA: isolated Olkoo Pay test webhook

POST /api/webhooks/olkoo-pay/test is disabled by default. It is not a payment
gateway and cannot change checkout selection, order status, or enrollment.

A supervised pilot may configure a single TEST space, business, application,
credential version and the existing base64-encoded 32-byte per-app webhook
secret using deployment secrets. Never use or copy a LIVE secret. Only the
trusted sandbox reservation flow can create olkoo_pay_test_intents bindings
for explicitly TEST-marked orders. The receiver validates that original-space
binding, not the gateway inherited from a central environment.

Required headers: Content-Type: application/json, Olkoo-Event-Id,
Olkoo-Event-Timestamp (Unix seconds), Olkoo-Event-Key-Version,
and Olkoo-Event-Signature (unpadded base64url HMAC-SHA256).
The signed bytes are UTF-8: olkoo-pay:merchant-webhook:v1, timestamp,
key version, event ID, then the exact JSON body, separated by LF. The
maximum clock skew is five minutes. Credential rotation is fail-closed:
one configured current key version is accepted.

HTTP 204 means the TEST evidence was stored, or the already stored body
matched exactly. It does not mean settled or even that an order was paid.
A conflicting terminal event is rejected; evidence contains a SHA-256 body
hash, not payer details. Invalid signatures are unauthorized. Keep TaraMoney
and the original KURSA checkout configuration unchanged during testing.

To run the cross-service regression, provide an ephemeral synthetic envelope
exported by the Olkoo Pay Java signer test through OLKOO_TEST_INTEROP_FIXTURE
in the PHPUnit process only. The test sends these exact bytes twice and
then rejects a signed-body modification. Do not configure this variable or
place a real credential in a fixture.
