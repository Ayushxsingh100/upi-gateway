# Optional API order-write limit

Set `ORDER_WRITE_RATE_LIMIT_ENABLED=true` to apply a supplemental budget to authenticated `POST /api/v1/orders`. The default when enabled is 60 attempts per merchant and payment environment in a fixed 60-second window starting at the first counted attempt. Set `ORDER_WRITE_RATE_LIMIT_MAX_ATTEMPTS` to change that budget. The feature is disabled by default.

This limit counts requests that pass the existing authentication and shared throttles, including invalid order bodies and retries. Order reads, account reads and payment callbacks use their existing controls. The supplemental limiter uses the Laravel database cache, so all application nodes must share the primary database, configured database cache table and cache prefix.

A request refused by the supplemental budget returns HTTP 429 with `{"message":"Order write rate limit exceeded."}`, `Retry-After` in seconds, `X-Order-Write-RateLimit-Limit`, and `X-Order-Write-RateLimit-Remaining` set to 0. The existing shared per-key and per-IP limits keep their response behavior. Disable the feature and refresh cached configuration on every instance to roll it back. The short-lived counter records expire on their own.
