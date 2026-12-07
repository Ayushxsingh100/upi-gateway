# Merchant API

The merchant API exposes `POST /api/v1/orders`, `GET /api/v1/orders/{orderNo}`, and `GET /api/v1/accounts`. Use the HTTPS origin configured for your installation. Send `Accept: application/json` and both the `X-Api-Key` and `X-Api-Secret` headers. Keep the secret on a merchant backend. The key determines the environment. Sandbox credentials use the `test_key_` prefix.

- To create an order, send JSON with `amount` (INR 1–100000, at most two decimal places) and `client_order_id` (letters, digits, underscores and hyphens, maximum 64 characters). If supplied, `redirect_url` must be HTTPS and match the merchant’s configured allowlist. Sandbox prohibits `payment_account_id`.
- Order lookup tries your gateway order number first, then your exact merchant reference, within the authenticated merchant and environment. Use the returned `payment_url` for checkout.
- The account list provides Live payment account selection and current allocation information for the authenticated merchant. Sandbox returns an empty list.
- The optional `Idempotency-Key` header accepts 16–128 case-sensitive ASCII letters, digits, periods, underscores, and hyphens. An identical retry returns HTTP 200 and the original order in its current state. A new order returns 201, a changed request with the same key returns 409, and invalid input returns 422. See [idempotency](API-ORDER-IDEMPOTENCY.md).
- HTTP 401 means invalid credentials, 403 means disabled merchant, and 404 covers an order unavailable to the authenticated caller. Apply `Retry-After` on 429. The default shared API limits still apply. Operators can enable an additional [order-write budget](API-ORDER-WRITE-LIMIT.md) that applies to create attempts, including replays.
- Verify webhooks using `X-Signature` and HMAC-SHA256 over the timestamp, a period and the exact raw request bytes, with the proper environment’s webhook secret. Process each verified event ID once and use order sequence/state rules to handle out-of-order delivery. See [webhook verification, retries, and recovery](WEBHOOK-OUTBOX.md).

Start with the [Sandbox quickstart](SANDBOX-API-QUICKSTART.md), import the [sanitized Postman collection](sandbox.postman_collection.json), or consult the [OpenAPI specification](openapi.json). The collection defaults to loopback and requires local synthetic Sandbox credentials.
