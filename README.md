# UPI Gateway

UPI Gateway is a self-hosted UPI payment orchestration project. It preserves the existing Paytm Business, Paytm PG, PhonePe PG, and Manual UPI payment paths alongside an isolated Application Sandbox.

> [!WARNING]
> **Under active development.** UPI Gateway has known unresolved security and financial correctness issues and is not currently recommended for production payment processing. Live payments and production releases are on hold. Use synthetic data and the isolated lab for development.

## Installation for evaluation

Follow the [browser installation guide](docs/BROWSER-INSTALLATION.md) and deployment instructions for [cPanel and shared hosting](docs/CPANEL.md) or a [VPS](docs/VPS.md). Use a reviewed bundle that includes PHP runtime dependencies and built assets. The standalone installer requires independent access to private server storage to retrieve the expiring setup code. Configure the [public document root or URL mount](docs/DEPLOYMENT.md) before opening setup.

## Development

Follow the [engineering constitution](AGENTS.md), [preservation rules](engineering/phase-01.2/ENGINEERING_PRESERVATION.md), and [offline development setup](engineering/phase-01.1/PRIVATE_BASELINE_SETUP.md). Passing synthetic regression tests establishes local behavior for those fixtures. Upstream provider compatibility remains unverified.

## Reference

- [Local evaluation](docs/LOCAL-EVALUATION.md)
- [Architecture](docs/ARCHITECTURE.md)
- [Merchant API and Sandbox](docs/API.md)
- [Operation](docs/OPERATIONS-STATUS.md) and [backup and recovery](docs/BACKUP-RECOVERY.md)
- [Release readiness](docs/RELEASE-READINESS.md) and [changelog](CHANGELOG.md)
- [Contributing](CONTRIBUTING.md)

## Security

Report vulnerabilities privately using the [security policy](SECURITY.md). Keep credentials, payment details, customer and merchant information, and vulnerability evidence out of issues, pull requests, and commits.

## License and attribution

The project is distributed under the [MIT license](LICENSE). The original copyright notice names Mayank Singh. Ayush Kumar Singh and Krishika maintain the project. Contributor attribution remains in the source notices and Git history.
