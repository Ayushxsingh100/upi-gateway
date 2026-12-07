# Architecture

Laravel serves merchant/admin pages, the merchant API, the checkout, and provider callbacks. Run the scheduler and database queue worker as separate processes. Database migrations and private storage are required for normal operation.

- Merchant API authentication binds both credentials to one merchant and payment environment. Sandbox orders use synthetic lifecycle transitions and separate webhook configuration.
- Orders remain scoped to the merchant and environment. Live allocation retains the existing account eligibility and rotation logic for Paytm Business, Paytm PG, PhonePe PG, and Manual UPI.
- Verified payment state and the immutable notification event commit together. The scheduler publishes due outbox events and the queue worker handles delivery. Event ID and signature support deduplication and verification. See the [outbox contract](WEBHOOK-OUTBOX.md).
- The merchant transaction list supports an exact order or merchant reference, status, and the inclusive order creation date range in the configured application timezone. Order detail paginates the active and archived webhook receipt metadata. Use the existing authorized administrative diagnostics to inspect detailed evidence.
- The Laravel and standalone installers both require independent private operator access. Configure the public root and private filesystem before installation. See the [installation guide](BROWSER-INSTALLATION.md).

See [Operations status](OPERATIONS-STATUS.md) for the read-only diagnostic command and [Release readiness](RELEASE-READINESS.md) for external evidence still required.
