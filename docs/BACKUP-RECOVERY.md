# Backup and recovery

Use database-native logical backups plus a private copy of deployment configuration, the matching application revision and built assets, storage needed by the installation, and the encryption keys authorized for the recovery. Keep keys protected and available to the recovery operator. Record engine version, migration status, and coordinate database and storage snapshots so they represent the same operational point.

1. Quiesce writers, scheduler, and workers before migration or a coordinated recovery snapshot. Follow the [outbox upgrade procedure](WEBHOOK-OUTBOX.md) for ready, delayed, reserved, and failed queue envelopes.
2. Take a transactional SQL backup using the engine client, such as `mysqldump --single-transaction --skip-lock-tables` or `mariadb-dump --single-transaction --skip-lock-tables`. Supply client credentials through private operator configuration. Store the encrypted backup off-host with restricted access.
3. Restore into an isolated, empty database with a matching application revision. Keep scheduling, queue delivery, and provider egress disabled. Verify migration status, exact decimal order amounts, merchant/environment ownership, recent outbox events and archived receipts. Verify representative credentials can be decrypted without displaying their values.
4. Record the restored database point and any events or writes after it. Reconcile those separately before resuming service. Verify key availability and the queue inventory before starting the matching scheduler and workers.

MySQL and MariaDB commit DDL independently. If a supported upgrade fails partway through, check the reported failing migration and keep writers stopped. Restore permissions or connectivity, then re-run `php artisan migrate --force`. The migrations accept an already-created compatible reservation table, credential checkpoint, or chart index. Schema conflicts require operator review.

The populated idempotency, credential rotation, webhook publication, and retained webhook history safeguards can refuse destructive rollback. Retain the migrated schema and recover forward when those guards apply. Use a pre-upgrade snapshot only with an explicit data recovery decision covering writes after the snapshot. For interrupted credential maintenance, follow [credential key recovery](CREDENTIAL-KEYS.md).
