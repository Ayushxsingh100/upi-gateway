# Private operational status

Run `php artisan gateway:status` as an authorized operator from the installation you intend to inspect. The command returns JSON for the configured application database, application key, local PHP write permissions, installation and migrations. It reports undelivered outbox counts and the age of the oldest event currently due. For the configured database queue, it also reports ready, delayed and reserved jobs, expired reservations and the age of the oldest ready job.

Exit status zero means the checks shown as available passed. Other queue drivers are marked `not_checked`. The command uses the existing dispatch eligibility rules and never dispatches a job or contacts a payment provider. It shows neither credential values nor exception details. Keep its output in private operations channels. The existing public health route has the same scope as before.

Backlog totals are on-demand database reads. A growing oldest age is a reason to check local scheduler and worker logs and confirm workers are consuming the expected queue. Database counts cannot establish that a process is running, that a webhook receiver is reachable, or that a provider is operational.

## Read-only reconciliation report

Run `php artisan orders:reconcile-report` from a private operator shell (`--json` for JSON output, `--limit=50` between `1` and `500` rows per bounded section). The command inspects local order, payment account, and webhook outbox records read-only without modifying financial state or contacting payment providers, and has no HTTP route.

- **Privacy defaults:** `order_no`, `event_id`, `utr`, and `provider_txn_id` are masked by default, internal database primary keys and credentials are omitted, and `webhook_outbox.last_error` is always mapped to sanitized error categories. Pass `--include-identifiers` only inside a secured operator session when unmasked order or payment references are strictly required for reconciliation, and handle the resulting output as confidential financial data.
- **Diagnostic scope:** Results separate `live` and `sandbox` counts, report duplicate `utr` / `provider_txn_id` entries conservatively as `potential_collision` (`confirmed_duplicate_credit: false`) grouped across `same_provider_namespace`, `cross_provider`, or `cross_environment`, differentiate automated provider-verified late recoveries from manual/Sandbox post-expiry orders, and explicitly state `total_matching`, `truncated`, unknown upstream provider settlement totals, and that queries run sequentially without an atomic snapshot under concurrent traffic.
