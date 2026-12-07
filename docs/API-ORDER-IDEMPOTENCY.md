# Optional order creation idempotency

Authenticated POST /api/v1/orders accepts an optional Idempotency-Key header of 16 to 128 ASCII letters, digits, periods, underscores or hyphens. Keys are case sensitive and scoped to a merchant and payment environment. Generate a new key for each new order and reuse that exact key only when retrying its original request.

A first valid request returns the usual 201 response. An identical retry returns 200 with the usual success envelope and the original order's current representation. Reusing a key for different validated content returns 409 with the message "This idempotency key was already used for a different request." Invalid headers use the API validation response. Requests without this header keep the existing response and client-reference validation.

The request identity covers amount at two decimal places, client order ID, explicit payment account, customer name, email and mobile, note and redirect URL. Omitted and null optional values are equivalent after the API's normal input trimming. Authentication, transport headers and unvalidated fields are excluded. Automatic account selection is recorded as a null requested account, so equivalent retries do not allocate again. Redirect destination policy applies when creating the original order.

Run migrations before routing traffic to this code. Reservations and orders commit together. Retain the reservation with its original order and preserve it in database backups. For an application rollback, drain in-flight writes and roll back the code while leaving the populated table intact. Clients requiring replay should wait for the feature to be restored before retrying. The migration permits removal of an empty table only.

Use the [Sandbox API quickstart](SANDBOX-API-QUICKSTART.md) to exercise replay locally.
