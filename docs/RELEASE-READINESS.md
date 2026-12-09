# Local release candidate

Complete these checks before considering any public or production release:

- Review the entire proposed commit range and generated artifacts for credentials, customer or merchant data, and private engineering evidence.
- Run syntax, lockfile integrity, offline regression, migration and rollback, independent-worker concurrency, frontend build, and standalone/Laravel browser installer checks from the exact candidate.
- Rehearse isolated restoration and confirm installer authorization, private storage, scheduler, worker, and logging on the intended host. Confirm the service identities, managed cPanel/shared-hosting constraints (local Alpine Nginx/Apache labs do not substitute for target-host testing), and cron/worker capabilities.
- Keep `composer --no-plugins audit --locked` and `npm audit --package-lock-only --ignore-scripts` current and resolve applicable security advisories before approving production.
- Obtain separate maintainer decisions for provider transaction identity (`UPI-003`, `C04`, `C05`), Paytm Business evidence authenticity (`UPI-006`), protected checkout and queue restructuring (`UPI-009`, `UPI-010`), actual key retirement (`UPI-021`), and qualified Indian legal/regulatory counsel review. Obtain authorized evidence for live provider compatibility before live processing.
- Activate the candidate CI workflow only after separately reviewing its dependencies, permissions, and the results of an approved hosted run.

Live payment operation and production deployment remain on hold. Review [installation](BROWSER-INSTALLATION.md), [operations status](OPERATIONS-STATUS.md), [backup recovery](BACKUP-RECOVERY.md), and [security reporting](../SECURITY.md).
