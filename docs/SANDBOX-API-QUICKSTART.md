# Sandbox API quickstart

Use a local installation and generate Sandbox credentials in **Settings**. Keep both values local. The commands below use a Bash shell with `SANDBOX_API_KEY` and `SANDBOX_API_SECRET` set privately. Use the same request key and client order ID when retrying one test order. Choose new values for a separate order.

```bash
base=http://127.0.0.1:8000
headers=(-H "X-Api-Key: $SANDBOX_API_KEY" -H "X-Api-Secret: $SANDBOX_API_SECRET")
body='{"amount":"12.01","client_order_id":"sandbox-first-order"}'

curl -sS -i "${headers[@]}" \
  -H 'Accept: application/json' -H 'Content-Type: application/json' \
  -H 'Idempotency-Key: sandbox-first-replay-01' \
  --data "$body" "$base/api/v1/orders"
```

The first request returns HTTP 201. Run it again with the same body and key to get HTTP 200 and the same `data.order_id`. Reusing that key with a different valid amount returns HTTP 409. The order response contains `environment: "sandbox"`, `test: true`, a null UPI intent and a Sandbox `payment_url`.

Open the returned `data.payment_url` on the same local installation and choose a simulated outcome. To check it, call `GET /api/v1/orders/{orderNo}` with the same Sandbox credentials and the returned `data.order_id`. The simulator has no Live payment effect. If the optional order-write budget is active, replay attempts count toward it. See [idempotency](API-ORDER-IDEMPOTENCY.md) and the [write limit](API-ORDER-WRITE-LIMIT.md).
