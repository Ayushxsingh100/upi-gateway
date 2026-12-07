# Local release candidate

Complete these checks before considering any public or production release:

- Review the entire proposed commit range and generated artifacts for credentials, customer or merchant data, and private engineering evidence.
- Run syntax, lockfile integrity, offline regression, migration and rollback, independent-worker concurrency, and frontend build checks from the exact candidate.
- Rehearse isolated restoration and confirm installer authorization, private storage, scheduler, worker, and logging on the intended host. Confirm the service identities and managed hosting restrictions.
- Resolve applicable locked dependency security advisories before approving production. Verify the selected changes with the full regression suite.
- Obtain separate maintainer decisions for provider transaction identity, Paytm Business evidence authenticity, protected checkout and queue restructuring, and actual key retirement. Obtain authorized evidence for live provider compatibility.
- Activate the candidate CI workflow only after separately reviewing its dependencies, permissions, and the results of an approved hosted run.

Live payment operation and production deployment remain on hold. Review [installation](BROWSER-INSTALLATION.md), [backup recovery](BACKUP-RECOVERY.md), and [security reporting](../SECURITY.md).
