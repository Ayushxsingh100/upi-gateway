# Engineering preservation

The reviewed baseline retains Paytm Business unofficial API, Paytm PG, PhonePe PG, Manual UPI and Application Sandbox. The original MIT license and source notices remain in place. The original audited snapshot and sensitive evidence are preserved independently in the maintainer workspace.

Preserve provider contracts, credentials handling, account/environment isolation, order and payment identities, UPI QR/intent behavior, and atomic webhook events. Before proposing protected changes, establish the affected source fingerprints, add offline characterization and record the maintainer approval in accordance with [AGENTS.md](../../AGENTS.md).

The [offline test setup](../phase-01.1/PRIVATE_BASELINE_SETUP.md) provisions a disposable MySQL schema and guards provider and webhook calls with synthetic fixtures. Running those tests establishes only the behavior exercised with the test data. Retain controlled evidence separately for live-provider verification and deployment readiness.

The original audit manifest and protected source manifest remain available to maintainers as controlled artifacts. Their SHA-256 values are `0e7b70fa8567e279f0e882a2b8843df011b9b85c03745b0807bff45a37b2cce2` and `6aa61d96574bb153d7397573ffd627ddc36e7c40b03cd5d9a2988aba7eb8ded8` respectively.
