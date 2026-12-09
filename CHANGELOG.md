# Changelog

## v0.1.0-alpha.2 (local review candidate)

- Added inline license-safe SVG `<link rel="icon">` declarations across all standalone `install.php` HTML views and added static `public/favicon.ico` so favicon requests never trigger pre-install redirects or installer session regeneration races; updated `docs/VPS.md` and `docs/BROWSER-INSTALLATION.md`.
- Added strictly read-only CLI diagnostic `php artisan orders:reconcile-report` (`--json`, `--limit=50`, confidential `--include-identifiers`) with default reference masking, omission of internal database IDs, allowlisted outbox error categories, live/sandbox and provider-namespace collision separation (`potential_collision` only), post-expiry vs automated late-payment recovery distinction, explicit truncated/unknown totals, and sequential non-atomic snapshot disclosure.
- Improved portable isolated regression/benchmark tooling under `engineering/phase-07/` (`run-phase7-windows.mjs`, `run.php`, `dependency-lock.test.mjs`, `benchmark-and-recovery.php`, `reconciliation-and-financial.php`, `windows-installer-race-test.mjs`).
- Updated `docs/OPERATIONS-STATUS.md` and `docs/RELEASE-READINESS.md`.

## v0.1.0-alpha.1 (2026-12-07)

- Added secure Laravel installer reauthorization after database configuration and maintained the separate standalone flow.
- Added optional merchant/environment-scoped order idempotency and order-write limiting, monotonic webhook publication fencing, and a maintenance-only credential re-encryption command.
- Added operator diagnostics, protected read-only administration, and merchant transaction filters with an inclusive local-date range. Standard order detail now shows paginated webhook metadata across active and archived records.
- Made supported partially applied schema upgrades resumable and guarded rollback when reservations or credential-rotation state are retained.
- Added source-aligned merchant API references, synthetic Sandbox examples, recovery and installation guidance, and a local CI candidate awaiting activation review.
