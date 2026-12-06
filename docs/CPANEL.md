# cPanel and shared PHP hosting

The Linux/POSIX standalone wizard can run from a browser and an authenticated hosting File Manager when the plan allows the private installation layout. SSH, root access, a cPanel Terminal, and PHP process execution are unnecessary for the browser setup on POSIX. The managed host must still support the prerequisites below. Keep production releases and live payments on hold.

## 1. Confirm hosting capabilities

- Ask the host which account owns and runs web PHP. A per-account worker that runs as your cPanel user is the simplest fit. If the worker has a different identity, ask the host to configure ownership and provide a private operator retrieval method. Changing the mode in File Manager cannot change the owner.
- Check MultiPHP Manager and the active web PHP handler against the [PHP and permission checklist](BROWSER-INSTALLATION.md#before-first-web-access). Ask the host to enable any missing extensions and confirm private file sessions, PHP's ability to select and use the private session directory, local filesystem locking, and permission changes.
- Ensure working HTTPS and confirm what the host logs or exports. If a proxy terminates TLS, ask the host to confirm the trusted origin and forwarded-header settings before setup. See [deployment layouts](DEPLOYMENT.md).
- Ask the host whether the domain can map to the application's `public/` directory. On an Apache plan with no public-only mapping, have the host confirm that the shipped root and public `.htaccess` files are active and that overrides permit their rewrite, `Options`, and `DirectorySlash` directives. Validate the actual static-serving path. A fixed unrestricted document root, shared PHP worker across unrelated accounts, or lack of private File Manager access makes the plan unsuitable unless the host can correct it.

## 2. Upload and restrict access

1. In File Manager, enable display of hidden files. Extract a reviewed bundle containing `vendor/autoload.php`, the built assets and the shipped hidden files into a dedicated application directory, preferably outside `public_html`. Keep the archive outside the web root and remove it after extraction.
2. In Domains, set the dedicated domain or subdomain's document root to the application's `public/` directory. For a URL prefix, use a provider-configured public-only mapping or the verified Apache layout described in [deployment layouts](DEPLOYMENT.md).
3. Verify that the account running web PHP owns the setup paths. In File Manager choose **Change Permissions** for `storage/` and `storage/framework/sessions/`, and give read, write and execute to the owner only (`0700`). Keep the application root and other setup parents free of group/other writes. Existing private setup files and `.env` require owner-only read/write (`0600`). Check PHP can write the required runtime and cache paths.
4. Verify routing, assets, and private-file denial with harmless canaries before entering credentials. Apache with both layouts was exercised in a controlled lab. Managed cPanel and LiteSpeed require host-specific verification.

## 3. Create the schema and authorize setup

1. In the cPanel database interface, create a dedicated database and a database user with a generated password. Assign that user the migration privileges for this schema, and record the complete cPanel-prefixed names and local endpoint.
2. Open the installation URL over HTTPS. In a separate authenticated cPanel tab, use File Manager to **View** `storage/installer-setup-token` inside the private application directory. Copy the code before the first colon into the wizard's authorization field. Follow the [browser installation guide](BROWSER-INSTALLATION.md#standalone-wizard) for code expiry, recovery, migrations, first administrator creation, and the lock check.
3. Use the final login link. Keep the installed marker and private configuration in place. Public merchant registration starts closed. If you intentionally enable it later with `ALLOW_REGISTRATION=true`, refresh any cached Laravel configuration using the host's PHP CLI or ask the host to do so.

Browser setup and ongoing operations have different hosting requirements. For later operation the plan also needs to support the scheduler and queue worker. Confirm the PHP CLI binary, cron cadence, and process limits with the hosting provider.

## Queue worker and scheduler

Webhook events now use a [transactional outbox](WEBHOOK-OUTBOX.md). The scheduler runs `webhooks:dispatch` before provider checks each minute; payment transactions record events without accessing the queue. Keep the two cron entries below. A queued event is not delivered until the worker records a successful merchant HTTP response. The outbox guide covers stale claims, failed jobs, outage recovery and event-ID deduplication.

Both cron entries below are required:

- The scheduler checks pending orders, performs the final provider check, expires unpaid orders, and checks eligible expired Live orders for late payments during the configured recovery window.
- The queue worker delivers merchant webhooks after payment, expiry, UTR review, or Sandbox events.

If the scheduler is missing, pending orders can remain pending past their expiry time. If the worker is missing, payment state can still be saved but webhook jobs remain in MySQL and merchants do not receive notifications.

### Find the PHP binary

In cPanel, confirm PHP 8.2+ in **MultiPHP Manager** or **Select PHP Version**. The PHP version selected for the domain and the PHP version used by Cron must match. If cPanel Terminal is available, run:

```bash
command -v php
php -v
```

On many cPanel hosts the binary is versioned, for example:

```text
/opt/cpanel/ea-php82/root/usr/bin/php
```

Use the path supplied by your host rather than assuming `/usr/local/bin/php`.

### Find the application path

In **File Manager**, open the directory containing `artisan`, `app/`, `public/`, and `vendor/`. That directory is the Laravel application path, for example:

```text
/home/ACCOUNT/upi-gateway
```

Do not use the `public/` subdirectory as the working directory for Artisan commands. The domain document root is `/home/ACCOUNT/upi-gateway/public`, but the cron working directory is `/home/ACCOUNT/upi-gateway`.

### Add the scheduler cron

In **Cron Jobs**, add a job that runs every minute. Replace `ACCOUNT`, the application path, and the PHP binary with your actual values:

```cron
* * * * * cd /home/ACCOUNT/upi-gateway && /opt/cpanel/ea-php82/root/usr/bin/php artisan schedule:run >> /home/ACCOUNT/upi-gateway/storage/logs/scheduler.log 2>&1
```

The scheduled `orders:check-pending` command operates with independent, bounded dual-phase execution protected by command-level distributed locking (`Cache::lock('scheduler:orders:check-pending')`) and `withoutOverlapping()`:
- **Phase 1 (Pending Verification)**: Checks up to `GATEWAY_PENDING_VERIFICATION_BATCH_SIZE` (default: 100, clamped 1–1000) due pending orders per cycle.
- **Phase 2 (Late-Payment Recovery)**: Independently checks up to `GATEWAY_LATE_PAYMENT_BATCH_SIZE` (default: 100, clamped 1–1000) due expired orders per cycle, with a 300-second recheck interval (`GATEWAY_LATE_PAYMENT_CHECK_INTERVAL_SECONDS`, min 120s) and a configurable recovery window (`GATEWAY_LATE_PAYMENT_GRACE_HOURS`, default 24h) measured from `expires_at`.

Both phases are isolated with dedicated error boundaries so pending exceptions or a large backlog of pending orders cannot starve late-payment recovery. Orders are selected fairly via round-robin ordering (`last_checked_at ASC NULLS FIRST, id ASC`), rotating failing or checked orders to the back of the queue. Distributed command locking (`GATEWAY_SCHEDULER_LOCK_SECONDS=300`) prevents concurrent direct CLI or cPanel cron executions from colliding. Keep `CACHE_STORE=database` and the migrated `cache_locks` table available. No automatic recovery is promised after the configured deadline.

### Add the database queue cron

Add a second cron job to process background webhook deliveries reliably without Supervisor or long-running daemon processes:

```cron
* * * * * cd /home/ACCOUNT/upi-gateway && /opt/cpanel/ea-php82/root/usr/bin/php artisan queue:work database --queue=default --stop-when-empty --max-time=50 --tries=6 --timeout=60 --memory=128 --sleep=3 >> /home/ACCOUNT/upi-gateway/storage/logs/queue.log 2>&1
```

**Options explained for cPanel shared hosting**:
- `--stop-when-empty`: The worker stops immediately as soon as all queued jobs have finished, releasing memory and CPU back to the server.
- `--max-time=50`: The worker stops after 50 seconds even if a large backlog of jobs exists. This guarantees that the process terminates cleanly before the next minute's cron job launches, preventing process accumulation and hitting cPanel max-concurrent-process limits.
- `--timeout=60`: Each individual job has a hard 60-second execution limit. This is strictly below the database queue `retry_after` setting (90 seconds), preventing another worker from reclaiming an active job.
- `--memory=128`: Halts the worker if memory consumption exceeds 128 MB, preventing out-of-memory crashes on resource-constrained shared accounts.
- `--tries=6`: Retries failed jobs up to 6 times according to the backoff schedule (`30s, 2m, 10m, 30m, 1h`).

### How to inspect logs

Shared-hosting cron jobs output to dedicated files in `storage/logs/`:

1. **Queue Worker Activity**:
   ```bash
   cat /home/ACCOUNT/upi-gateway/storage/logs/queue.log
   # Or monitor live output if terminal is available:
   tail -n 50 -f /home/ACCOUNT/upi-gateway/storage/logs/queue.log
   ```
2. **Scheduler Execution**:
   ```bash
   cat /home/ACCOUNT/upi-gateway/storage/logs/scheduler.log
   tail -n 50 -f /home/ACCOUNT/upi-gateway/storage/logs/scheduler.log
   ```
3. **Structured Application & Queue Events**:
   Structured log entries for queue worker lifecycle events (`started processing job`, `completed job successfully`, `encountered exception`, and `failed permanently`) are automatically written to `storage/logs/laravel.log` without exposing merchant secrets, API keys, or payment credentials.

### How to recover failed jobs

When a webhook job exhausts all 6 delivery attempts, it is moved to the `failed_jobs` table and logged in `storage/logs/laravel.log`:

```bash
# 1. View all failed queue jobs
/opt/cpanel/ea-php82/root/usr/bin/php artisan queue:failed

# 2. Retry all failed queue jobs
/opt/cpanel/ea-php82/root/usr/bin/php artisan queue:retry all

# 3. Retry a specific job by ID or UUID
/opt/cpanel/ea-php82/root/usr/bin/php artisan queue:retry <failed-job-id>

# 4. Discard an unrecoverable failed job
/opt/cpanel/ea-php82/root/usr/bin/php artisan queue:forget <failed-job-id>

# 5. Retry a specific transactional outbox webhook event
/opt/cpanel/ea-php82/root/usr/bin/php artisan webhooks:retry <event-id>
```

### How to disable cron jobs safely

If maintenance or database migration is required:
1. Open cPanel **Cron Jobs**.
2. Edit or comment out the two cron commands (or prepend `#`).
3. Running worker processes will finish their active job within 50–60 seconds and exit.
4. While cron is disabled, orders and webhook events are safely recorded in the database `webhook_outbox` and `jobs` tables without data loss.
5. Re-enable the cron jobs when maintenance is complete; the workers will process pending jobs in order.

### Log rotation and disk usage considerations

Appending cron output (`>> storage/logs/queue.log 2>&1`) will cause log files to grow over time on busy production systems. To prevent filling up your cPanel disk quota:
1. Configure cPanel log rotation or add a weekly maintenance cron:
   ```cron
   0 0 * * 0 truncate -s 0 /home/ACCOUNT/upi-gateway/storage/logs/queue.log
   0 0 * * 0 truncate -s 0 /home/ACCOUNT/upi-gateway/storage/logs/scheduler.log
   ```
2. Or use daily log rotation for Laravel logs by setting `LOG_STACK=daily` or `LOG_DAILY_DAYS=14` in `.env`.

### Recovering a stale scheduler lock

If the scheduler stops running because a previous process left a lock behind, clear only Laravel's scheduler cache from the application directory:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan schedule:clear-cache
```

Then confirm the scheduler cron is enabled and inspect `storage/logs/scheduler.log`. Do not delete application tables or cache files manually as a first response.

### Scaling note

Pending-order provider checks currently run synchronously inside `orders:check-pending`. This is simple and safe for smaller installations, but a large number of pending orders or slow provider responses can make one-minute scheduler runs take longer. Monitor scheduler duration and database load; do not change queue architecture or retry settings without measuring the workload first.

### Provider verification ownership and recovery

Set `GATEWAY_VERIFICATION_NODE_ID` to one stable, unique, non-placeholder value for each server or container that can run PHP, cron, or queue commands. Production refuses to verify payments when this value is missing or still set to the `.env.example` placeholder. Do not reuse a value across VPS nodes. The first run also creates `storage/framework/verification-node-installation-id`; do not copy that runtime file between servers. The database node registry rejects two independent installations using the same node ID. A provider check records the registered node instance, PID, and process-start identity. An expired time lease alone never proves that its HTTP request stopped: same-node takeover happens only after the exact process is confirmed dead or its PID has been reused. Permission errors, missing process-inspection functions, and ownership on another node fail closed.

On shared hosting, confirm that `proc_open` and either `/proc` or `ps` are available. If they are disabled, normal checks still release their leases, but an abruptly terminated check may require manual recovery. For a remote-node or unknown-liveness lease, first stop the recorded PHP process or the entire recorded node and verify it cannot still make the provider request. Then obtain the exact `verification_token` for that order from the database and run:

```bash
/opt/cpanel/ea-php82/root/usr/bin/php artisan orders:recover-verification-lease ORDER_ID EXECUTION_TOKEN GENERATION OPERATOR "RECOVERY REASON" --confirm-stopped
```

The command requires the numeric order database ID, exact expired execution token and generation, operator identity, and a non-empty reason. It rejects terminal orders and owners that are positively alive. For a remote node or unknown liveness, independently stop the node and also pass `--confirm-node-shutdown`. Successful recovery creates immutable database audit history. `--confirm-stopped` is an operator safety assertion, not an automatic process kill. Never use it merely because 300 seconds elapsed. If process termination is not certain, leave the lease in place and investigate; this deliberately favors preventing overlapping provider calls over availability.

## Session Security & Key Rotation on cPanel

### Session Encryption at Rest
New installations generated from the `.env.example` template have `SESSION_ENCRYPT=true` enabled by default. Session payloads stored in the database `sessions` table are encrypted with AES-256-CBC using your unique `APP_KEY`. This guards against session hijacking if database backups (`.sql` dumps) or phpMyAdmin exports are accessed.

### Enabling Encryption on an Existing cPanel Site
If upgrading an existing cPanel installation that had `SESSION_ENCRYPT=false`:
1. Note that enabling encryption invalidates active sessions on their next request. Merchants and administrators currently logged in will be prompted to re-enter their credentials. The application handles this gracefully without HTTP 500 errors.
2. In cPanel **File Manager**, edit `/home/USERNAME/upi_gateway/.env` (enable "Show Hidden Files" in Settings).
3. Set `SESSION_ENCRYPT=true`.
4. In cPanel Terminal (or via SSH), clear and rebuild cache:
   ```bash
   php artisan config:cache
   ```
5. All newly written sessions are encrypted at rest immediately.

### Key Rotation (`APP_PREVIOUS_KEYS`)

Before retiring a previous key, follow the [credential key guide](CREDENTIAL-KEYS.md). Ask the host to run the CLI verification if your account has no terminal.
If you need to rotate `APP_KEY` due to key compromise or periodic security rotation:
1. Run `php artisan key:generate --show` in Terminal (or SSH) to generate a new key.
2. In `.env`, assign the old key to `APP_PREVIOUS_KEYS` and the new key to `APP_KEY`:
   ```env
   APP_KEY=base64:NEW_KEY...
   APP_PREVIOUS_KEYS=base64:OLD_KEY...
   ```
3. Run `php artisan config:cache`.
4. Active sessions decrypt seamlessly via `APP_PREVIOUS_KEYS` and are rewritten under `APP_KEY`. Retire a previous key only after verifying that all sensitive data encrypted with it has been migrated or can be recovered. Session expiry alone does not cover encrypted merchant and provider records.

### Multi-Server / Cluster Consistency
If you distribute traffic across multiple cPanel or VPS nodes sharing a central MySQL database, all servers must have the identical `APP_KEY` and cipher configuration.

## Security after installation

Use HTTPS, keep `APP_DEBUG=false`, keep credentials private, and preserve the owner-only installation permissions described in the [browser installation guide](BROWSER-INSTALLATION.md). Update PHP, MySQL, dependencies, and the OS. Back up MySQL before migrations. Configure a queue worker for queued webhook delivery and cPanel Cron for `php artisan schedule:run` every minute.

See [BROWSER-INSTALLATION.md](BROWSER-INSTALLATION.md) for the common wizard flow and screenshots.
