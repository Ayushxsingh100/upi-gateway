# AGENTS.md — UPI Gateway Engineering Constitution and Preservation Policy

## 1. Project identity

**Project:** UPI Gateway

**Maintainers:**
- Ayush Kumar Singh
- Krishika

**Project philosophy:** Independence, self-hosting, affordability, developer freedom, security, reliability and preservation of existing functionality.

This document defines the fundamental engineering rules governing all future development, maintenance, security improvements, architectural changes and AI-assisted modifications to UPI Gateway.

These rules apply to every developer, coding agent and automated engineering process working on this repository.

## 2. Fundamental project mission

UPI Gateway exists to reduce dependency on conventional commercial payment gateways, including but not limited to:

- Razorpay
- Cashfree
- Other similar third-party payment gateways and aggregators

The project aims to provide merchants and developers with greater control over their payment infrastructure through a self-hosted UPI payment orchestration, checkout and verification platform.

The objective is to minimize unnecessary intermediary dependencies, reduce operational costs, improve transparency and allow developers to manage their own payment infrastructure wherever technically and legally feasible.

The application does not replace the underlying UPI network, banks or authorized payment service infrastructure.

Never lose sight of this original mission while improving the project.

## 3. Preserve the original innovation

The existing project contains unconventional, unofficial, experimental and creatively engineered integrations, commonly referred to by the maintainers as "jugaad."

These implementations are intentional and may represent significant historical engineering effort, experimentation and provider-specific knowledge.

Unconventional implementation does not automatically mean incorrect implementation.

Unofficial integration does not automatically mean unnecessary integration.

Complex provider-specific behavior does not automatically mean poor engineering.

Before changing any such mechanism, understand:

- Why it exists.
- What problem it solves.
- What dependency it eliminates.
- What provider behavior it relies upon.
- What alternatives were previously unavailable.
- What would stop working if it were removed.
- Whether the implementation relies on authorized access.
- Whether the proposed replacement would undermine the project's mission.

Do not discard existing innovations merely to make the code resemble conventional payment gateway architecture.

## 4. Protected payment integrations

The following integrations and associated behavior are designated as protected core functionality:

- Paytm Business unofficial API integration.
- Paytm Business payment status verification.
- Paytm Payment Gateway integration.
- PhonePe Payment Gateway integration.
- Manual UPI payment integration.
- Dynamic UPI QR generation.
- UPI intent generation.
- UTR-based payment verification.
- Existing payment account allocation mechanisms.
- Provider-specific authentication mechanisms.
- Provider-specific transaction identification.
- Payment provider response interpretation.
- Existing provider-specific compatibility workarounds.
- Any additional unconventional integrations discovered in the repository.

This list is not exhaustive.

If an undocumented integration is discovered, treat it as potentially protected until its purpose and behavior have been established.

## 5. Strict provider integration preservation rules

Without explicit maintainer approval, never:

1. Remove an existing payment provider integration.
2. Disable an existing provider by default.
3. Replace an unofficial API with another commercial payment gateway.
4. Change provider API endpoints.
5. Change provider-specific HTTP headers.
6. Change request payload structures.
7. Change response parsing behavior.
8. Change provider authentication mechanisms.
9. Change signature generation algorithms.
10. Remove provider-specific parameters.
11. Remove compatibility workarounds.
12. Change transaction reference formats.
13. Change UPI intent parameters.
14. Change QR code payment semantics.
15. Change payment verification criteria.
16. Change provider-specific timeout or retry behavior without compatibility analysis.
17. Introduce mandatory dependence on Razorpay, Cashfree or another intermediary.
18. Silently substitute simulated payment behavior for genuine payment verification.
19. Remove a provider simply because its API is undocumented.
20. Rewrite a functioning adapter merely to satisfy stylistic preferences.

Any proposed exception must be documented, justified, tested and explicitly approved.

## 6. Anti-dependency policy

Do not introduce new mandatory external services that undermine the project's self-hosted philosophy.

Prefer:

- Self-hosted components.
- Open-source libraries.
- Local processing.
- Open standards.
- Direct authorized provider integrations.
- Replaceable infrastructure.
- Optional integrations.
- Provider-independent interfaces.
- Portable databases.
- Reproducible deployments.

Avoid unnecessary dependence on:

- Commercial payment aggregators.
- Proprietary SaaS infrastructure.
- Mandatory paid APIs.
- Vendor-specific cloud services.
- External authentication platforms.
- External analytics services.
- Remote licensing systems.
- Centrally controlled proprietary services.

An external dependency may be introduced when genuinely necessary, but its purpose, costs, privacy implications, security implications and replacement strategy must be documented.

No new mandatory commercial payment gateway dependency may be introduced without maintainer approval.

## 7. Preserve first, improve second

All engineering work must follow this sequence:

1. Understand the existing implementation.
2. Document its current behavior.
3. Identify the original purpose.
4. Identify its dependencies.
5. Establish a behavioral baseline.
6. Create characterization tests.
7. Evaluate security and financial risks.
8. Design the smallest compatible improvement.
9. Evaluate potential regressions.
10. Implement only the approved change.
11. Execute relevant regression tests.
12. Verify that existing legitimate functionality remains intact.
13. Document the results.
14. Maintain a rollback strategy.

Never begin by rewriting a working subsystem without first establishing what must be preserved.

## 8. Protected architecture and financial invariants

Preserve the following existing architectural strengths unless an explicitly approved replacement provides equal or stronger guarantees:

- Atomic payment state and webhook event persistence.
- Transactional webhook outbox.
- Merchant ownership validation.
- Multi-merchant data isolation.
- Live and sandbox separation.
- Payment evidence validation.
- Verification lease fencing.
- Verification generation controls.
- Database transaction boundaries.
- Concurrency protections.
- Payment account eligibility checks.
- Payment account rotation.
- Duplicate payment protections.
- Webhook signatures.
- Webhook event identity.
- Webhook retry mechanisms.
- SSRF protections.
- Late-payment recovery.
- Administrative audit trails.
- Financial record preservation.

Never weaken an existing financial or security invariant merely to simplify the implementation.

Do not preserve known incorrect or insecure behavior as an invariant. Document the defect and obtain approval for a compatible correction.

## 9. Security improvement philosophy

The objective of security engineering is to strengthen the existing payment architecture, not unnecessarily eliminate its capabilities.

Where practical, improve security around existing provider adapters through:

- Stronger input validation.
- Merchant isolation.
- Secure credential storage.
- Secret redaction.
- Improved authentication.
- Stronger authorization.
- Transaction identity protection.
- Financial precision.
- Replay protection.
- Idempotency.
- Concurrency protection.
- Secure error handling.
- Rate limiting.
- Auditable operations.
- Network destination validation.
- Improved monitoring.
- Failure recovery.
- Dependency verification.
- Automated regression testing.

Prefer compatible defensive controls around existing integrations before considering internal rewrites.

However, do not conceal vulnerabilities or preserve unsafe behavior merely because it previously appeared to work.

If a protected mechanism presents a serious risk, document it, propose the smallest effective correction and prevent unsafe production use until the issue is resolved.

## 10. Responsible handling of unofficial integrations

Unofficial integrations must be treated as intentional but potentially fragile dependencies.

For each unofficial integration, document:

- Original purpose.
- Existing behavior.
- Required credentials.
- Authentication assumptions.
- External endpoints.
- Data transmitted.
- Data received.
- Payment verification assumptions.
- Known limitations.
- Availability risks.
- Provider policy risks.
- Security risks.
- Failure behavior.
- Recovery behavior.
- Compatibility requirements.

Do not remove an integration solely because official documentation is unavailable.

Do not fabricate provider guarantees.

Do not bypass provider authentication, access restrictions, security controls or merchant eligibility requirements.

Do not introduce unauthorized access to payment systems.

If authorized operation or provider compatibility cannot be established, retain the implementation for investigation but do not assume it is safe for live use.

## 11. Mandatory provider behavior snapshots

Before modifying any provider-sensitive code, create a protected behavioral baseline.

Record:

- Provider class and interface.
- Relevant source file hashes.
- Existing endpoint configuration.
- HTTP method.
- Request field names.
- Request structure.
- Response structure.
- Response interpretation.
- Authentication requirements.
- Signature behavior.
- Transaction identifier handling.
- Currency representation.
- Amount representation.
- Success conditions.
- Failure conditions.
- Pending conditions.
- Timeout behavior.
- Exception behavior.
- Retry behavior.
- Checkout behavior.
- Verification behavior.

Redact all sensitive credentials and personal information.

Store this documentation under:

`engineering/preservation/provider-contracts/`

These records represent observed application behavior, not necessarily officially supported provider contracts.

## 12. Mandatory characterization and regression tests

Before modifying protected functionality, establish tests that capture its existing legitimate behavior.

Use:

- Synthetic provider responses.
- Sanitized, lawfully obtained fixtures.
- Mock HTTP servers.
- Isolated test databases.
- Test merchant accounts.
- Test credentials.
- Local webhook receivers.
- Controlled queue workers.
- Controlled scheduler processes.

The regression suite should cover:

- Existing provider request formats.
- Existing response parsing.
- Authentication and signature generation.
- Dynamic QR generation.
- UPI intent construction.
- Order creation.
- Account allocation.
- Payment verification.
- UTR validation.
- Payment evidence binding.
- Successful payment handling.
- Failed payment handling.
- Pending payment handling.
- Duplicate transaction handling.
- Late-payment recovery.
- Provider timeout handling.
- Webhook event generation.
- Webhook signing.
- Webhook delivery and retry behavior.

Never contact live payment providers or initiate real payments during automated regression testing.

Never weaken a test simply to make a changed implementation pass.

Characterization tests may document existing defects, but known incorrect behavior must not be treated as an acceptable correctness requirement.

## 13. Backward compatibility policy

Preserve existing legitimate externally observable behavior wherever possible.

Protected compatibility surfaces include:

- Merchant API routes.
- Request field names.
- Response field names.
- Authentication headers.
- Order identifiers.
- Payment status values.
- Checkout URLs.
- QR behavior.
- Webhook payload formats.
- Webhook event names.
- Signature verification contracts.
- Environment configuration.
- Existing database records.
- Existing encrypted credentials.
- Merchant configuration.
- Provider configuration.
- Existing installation workflows.

If a breaking change becomes necessary:

1. Document the reason.
2. Identify affected merchants and integrations.
3. Propose a migration strategy.
4. Consider a compatibility layer.
5. Introduce versioning where appropriate.
6. Provide a rollback strategy.
7. Create migration and regression tests.
8. Obtain explicit maintainer approval.

Security defects must not be indefinitely retained for backward compatibility. Necessary incompatible security changes require a controlled migration.

## 14. No unnecessary rewrites

Do not rewrite the project into a different framework merely because another framework is fashionable.

Do not introduce microservices unnecessarily.

Do not replace Laravel components without a demonstrated engineering benefit.

Do not introduce excessive abstractions, dependencies or architectural complexity.

Do not remove custom engineering mechanisms without understanding why conventional alternatives were insufficient.

Prefer incremental improvements supported by evidence.

Refactoring must preserve legitimate behavior unless an explicitly approved change intentionally modifies it.

## 15. Payment correctness takes priority

The project must never report a successful payment without sufficiently trustworthy evidence.

Never weaken:

- Transaction amount validation.
- Currency validation.
- Merchant identity validation.
- Provider identity validation.
- Payment account validation.
- Transaction reference validation.
- Environment validation.
- Duplicate transaction protection.
- Order state consistency.

Never treat a customer redirect, frontend success message, unverified callback or customer-submitted transaction reference alone as conclusive proof of payment.

The objective of avoiding conventional payment gateways must never override financial correctness.

## 16. Engineering change classification

Classify every proposed change before implementation.

### Category A — Non-functional improvements

Examples:

- Documentation.
- Comments.
- Formatting.
- Non-sensitive logging.
- Development tooling.
- Test scaffolding.

These may proceed within an explicitly assigned development task if they do not change runtime behavior.

### Category B — Compatible internal improvements

Examples:

- Performance improvements.
- Internal refactoring.
- Improved error handling.
- Additional observability.
- Database indexing.
- Compatible security controls.

These require documented impact analysis and relevant regression testing.

### Category C — Protected behavior changes

Examples:

- Provider endpoint changes.
- Authentication changes.
- Request or response contract changes.
- Payment verification changes.
- Payment state transition changes.
- QR or UPI intent changes.
- Webhook contract changes.
- Financial uniqueness changes.
- Changes to provider-specific workarounds.

These require explicit maintainer approval before implementation.

### Category D — Mission-altering changes

Examples:

- Mandatory Razorpay integration.
- Mandatory commercial payment gateway dependency.
- Removing a core provider.
- Replacing self-hosted infrastructure with mandatory SaaS.
- Centralizing payment processing through a proprietary intermediary.

These are prohibited unless the maintainers explicitly revise the project's fundamental mission.

When classification is uncertain, use the more restrictive category.

## 17. Mandatory pre-change impact assessment

Before modifying a protected component, produce a change proposal containing:

- Change title.
- Reason for the change.
- Related audit finding IDs.
- Affected files.
- Affected providers.
- Existing behavior.
- Proposed behavior.
- Security implications.
- Financial implications.
- Compatibility implications.
- Dependency implications.
- Impact on project independence.
- Potential regression risks.
- Required tests.
- Migration requirements.
- Rollback procedure.
- Required maintainer approval.

Do not implement protected behavior changes while approval remains outstanding.

## 18. Protected component registry

Maintain a registry under:

`engineering/preservation/PROTECTED_COMPONENTS.md`

For every protected component, record:

- Component name.
- File paths.
- Relevant methods.
- Original purpose.
- Dependencies.
- Existing behavior.
- Financial significance.
- Security significance.
- Compatibility requirements.
- Known limitations.
- Related regression tests.
- Modification restrictions.
- Current verification status.

Discover the exact protected files from the actual repository.

Do not rely exclusively on filenames mentioned in previous documentation.

## 19. Source integrity and change tracking

Maintain the original audited source snapshot as an immutable reference.

Use version control for all subsequent engineering work.

Requirements:

- Preserve original source hashes.
- Maintain a clean baseline.
- Use dedicated development branches.
- Make small, reviewable commits.
- Avoid unrelated modifications.
- Document affected files.
- Record dependency changes.
- Preserve legitimate historical attribution.
- Review provider-sensitive diffs.
- Maintain rollback capability.
- Never rewrite historical attribution to conceal original contributions.

Do not silently modify protected files.

## 20. Provider preservation verification gate

Before considering any engineering task complete, answer:

1. Were existing payment provider integrations modified?
2. Were provider endpoints changed?
3. Were provider headers or payloads changed?
4. Were provider authentication mechanisms changed?
5. Were unconventional compatibility workarounds removed?
6. Were payment verification rules changed?
7. Were merchant-facing contracts changed?
8. Were new mandatory external dependencies introduced?
9. Were financial or security invariants weakened?
10. Were applicable regression tests executed?
11. Did any tests fail?
12. Was explicit approval obtained for protected changes?
13. Does the change preserve the project's original mission?

If an unauthorized protected change is discovered, stop and report it.

Do not hide the change or attempt to justify it after implementation.

## 21. Engineering audit findings do not automatically authorize modifications

The existing engineering audit contains confirmed defects, suspected risks and recommended improvements.

An audit finding is not automatic permission to remove or replace a component.

For every relevant finding:

- Investigate its actual root cause.
- Evaluate existing mitigating controls.
- Distinguish implementation defects from integration limitations.
- Identify the smallest compatible correction.
- Evaluate provider-specific consequences.
- Protect legitimate existing functionality.
- Establish regression tests.
- Obtain approval where required.

For example, a finding concerning an unofficial Paytm endpoint must not automatically result in removal of the Paytm Business integration.

The preferred approach is to understand its trust model and strengthen surrounding validation where feasible, while explicitly documenting residual risks and operational restrictions.

## 22. Release and production safeguards

Public source development is authorized at `https://github.com/Ayushxsingh100/upi-gateway`. Review proposed public files and reachable history for sensitive disclosures before pushing. Keep private audit artifacts, provider evidence, credentials, customer or merchant data, and detailed exploitation instructions for unresolved vulnerabilities out of public Git history.

Keep production releases and live payment processing on hold until applicable release blockers have been resolved and verified. Public availability does not establish production readiness. Do not enable automatic production deployments.

Do not:

- Process real payments during development.
- Contact live payment providers without explicit authorization.
- Use production credentials in test environments.
- Modify production databases.
- Expose merchant credentials.
- Publish private audit artifacts containing sensitive details.
- Claim production readiness without sufficient evidence.
- Claim guaranteed compatibility with undocumented providers.
- Claim legal or regulatory approval without verification.

Preserve the source implementation of protected integrations while evaluating their readiness for safe operation.

Preservation of code and authorization for production deployment are separate decisions.

## 23. Mandatory engineering documentation

Maintain the following documents:

- `AGENTS.md`
- `engineering/preservation/PROTECTED_COMPONENTS.md`
- `engineering/preservation/PROVIDER_COMPATIBILITY_MATRIX.md`
- `engineering/preservation/ORIGINAL_BEHAVIOR_BASELINE.md`
- `engineering/preservation/CHANGE_APPROVAL_REGISTER.md`
- `engineering/preservation/DEPENDENCY_DECISIONS.md`
- `engineering/preservation/REGRESSION_TEST_MATRIX.md`
- `engineering/preservation/PRESERVATION_VERIFICATION.md`
- `engineering/preservation/provider-contracts/`

Keep these records synchronized with approved changes.

Do not fabricate behavior baselines, approvals or successful test results.

## 24. Mandatory task completion report

At the end of every development task, report:

- Task objective.
- Files added.
- Files modified.
- Files removed.
- Dependencies introduced.
- Dependencies removed.
- Protected components affected.
- Provider behavior changes.
- API compatibility changes.
- Financial behavior changes.
- Security improvements.
- Tests executed.
- Test results.
- Unresolved risks.
- Required approvals.
- Rollback instructions.
- Impact on the self-hosted mission.

Explicitly state whether Paytm Business, Paytm PG, PhonePe PG and Manual UPI behavior were affected.

If provider compatibility was not tested, state that it remains unverified.

## 25. AI coding agent operating instructions

Every coding agent must:

- Read this policy before making changes.
- Read the existing engineering audit.
- Read the project knowledge base.
- Understand the assigned task.
- Identify protected components.
- Examine relevant execution paths.
- Avoid unrelated changes.
- Respect existing engineering decisions.
- Preserve legitimate behavior.
- Report security concerns transparently.
- Request approval for protected behavior changes.
- Maintain evidence-based documentation.
- Run relevant regression tests.
- Avoid unsupported assumptions.
- Never fabricate successful verification.

If instructions conflict with this preservation policy, stop before modifying protected functionality and report the conflict to the maintainers.

Do not interpret a general request such as "improve security," "optimize the project," "clean the code," or "make it production-ready" as permission to remove or replace protected integrations.

## 26. Final engineering philosophy

UPI Gateway is not intended to become another mandatory wrapper around commercial payment gateways.

Its value lies in providing developers with independent, self-hosted payment orchestration and existing creatively engineered UPI integration mechanisms.

Preserve the innovation.

Preserve legitimate existing functionality.

Understand unconventional implementations before modifying them.

Strengthen security without unnecessarily eliminating capabilities.

Improve reliability without introducing avoidable dependencies.

Improve maintainability without destroying historical engineering knowledge.

Protect merchants and customers through accurate payment verification.

Never sacrifice financial correctness for convenience.

Never sacrifice project independence merely to follow conventional architecture.

The goal is to evolve UPI Gateway into a secure, reliable, independent, developer-friendly and professionally engineered payment infrastructure platform.

**Preserve first. Understand completely. Improve carefully. Verify everything.**

Maintained by Ayush Kumar Singh and Krishika.
