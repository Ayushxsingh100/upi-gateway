# Contributing

Ayush Kumar Singh and Krishika maintain UPI Gateway. Read [AGENTS.md](AGENTS.md) before changing code and follow the [offline lab setup](engineering/phase-01.1/PRIVATE_BASELINE_SETUP.md).

1. Work on a dedicated branch and identify any protected interfaces.
2. Capture current behavior with synthetic data and request approval for changes to protected behavior.
3. Reproduce dependencies with the committed lockfiles. Use a disposable MySQL or MariaDB instance and synthetic merchant credentials.
4. Run PHP and frontend checks, the database suite, and any applicable independent-worker scenarios. Include exact commands, runtime versions, and failures in review evidence.
5. Keep secrets, private engineering evidence, real provider responses, and real customer records out of commits. Follow the [private security reporting policy](SECURITY.md) for vulnerabilities.

Contributions are distributed under the [MIT license](LICENSE). Preserve existing source notices and Git attribution.
