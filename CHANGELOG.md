# Changelog

## Unreleased local review candidate

- Added secure Laravel installer reauthorization after database configuration and maintained the separate standalone flow.
- Added optional merchant/environment-scoped order idempotency and order-write limiting, monotonic webhook publication fencing, and a maintenance-only credential re-encryption command.
- Added operator diagnostics, protected read-only administration, and merchant transaction filters with an inclusive local-date range. Standard order detail now shows paginated webhook metadata across active and archived records.
- Made supported partially applied schema upgrades resumable and guarded rollback when reservations or credential-rotation state are retained.
- Added source-aligned merchant API references, synthetic Sandbox examples, recovery and installation guidance, and a local CI candidate awaiting activation review.
