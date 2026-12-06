# Application key rotation

Laravel uses the application key for encrypted merchant API and webhook secrets, payment-account credentials, sessions, and encrypted cookies. Previous keys allow Laravel to read older ciphertext. Reading a persistent credential leaves its ciphertext in place.

1. Prepare and test recovery from a restricted database backup. Keep the corresponding key material in separate private storage. Record which keys each retained backup needs.
2. Coordinate the change across application instances and workers. Keep earlier keys in `APP_PREVIOUS_KEYS` while records can still depend on them. Refresh cached configuration and restart long-running workers so each process uses the intended keys.
3. Before retirement, pause writes, resolve any database replica lag and run `php artisan credentials:verify-active-key` against the primary database. The command reads stored credentials, reports aggregate counts and exits unsuccessfully if any value cannot decrypt with the active key alone. Retain previous keys if the command fails or the scan is interrupted.
4. Retire a key from running services only after the persistent credential check passes and you have accounted for sessions, cookies, in-flight work, all application instances, and retained backups. Keep the keys needed for old backups until those backups are retired or independently verified with their replacement keys.

## Re-encrypt persistent credentials

1. Apply the checkpoint migration and test a restricted backup of the affected tables and existing checkpoint. Verify a restore in an isolated database with the matching keys. Enable Laravel maintenance mode on every instance. Stop web and administrative writes, schedulers, queue workers and any alternate writer. Use the primary database and keep the same active key, ordered fallback keys and cipher on every process.
2. Run `php artisan credentials:reencrypt --confirm-quiesced`. Add `--batch-size=100` to set a bounded batch or `--max-batches=N` for a clean pause. The database checkpoint records the current table and final ID in the same transaction as that batch's changes. Restrict access to it with the same database controls as the credentials. It stores a nonplaintext configuration tag and progress only.
3. Resume with the same command and key configuration after interruption. A malformed value or changed credential aborts the current batch. Keep writes stopped and investigate using restricted tools. If recovery requires restoring a backup, restore credential rows and their matching checkpoint together under the corresponding key configuration. Use `--restart` to start a fresh scan after a completed checkpoint.
4. Run `php artisan credentials:verify-active-key` while writes remain stopped. Verify an isolated restore separately before reopening traffic. Preserve the predecessor keys, sessions and backup-key inventory. The command performs no key retirement.

Application rollback disables use of the new command and keeps the checkpoint and rotated ciphertext in place. Retain both active and prior key material. The checkpoint migration refuses to drop existing progress.
