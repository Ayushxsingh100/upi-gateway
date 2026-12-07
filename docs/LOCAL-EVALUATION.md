# Windows and Linux evaluation

Use PHP 8.2 or later with Composer and the PHP extensions required by the existing lockfile and installer. Use Node.js 22.12 or later for the Vite build. Use a dedicated MySQL or MariaDB schema and account. Install locked PHP and frontend dependencies with `composer install` and `npm ci`, then run `npm run build`.

On Windows, check that your CLI and web server use the expected PHP binary and configuration. Use the [Windows lab instructions](../engineering/phase-01.1/PRIVATE_BASELINE_SETUP.md) for isolated test provisioning. Keep the Laravel storage and operator-code location private through Windows filesystem ACLs.

On Linux, make only the storage and bootstrap cache paths writable by the intended application identity, and keep setup codes and key material outside the web root with restricted access. Use the [VPS guide](VPS.md) for HTTPS, Nginx, PHP-FPM, scheduler, queue, and logs. For Apache public document roots and web mounts, see [deployment](DEPLOYMENT.md). For shared hosting, see [cPanel](CPANEL.md) and verify that the host grants private operator access, compatible PHP and storage, and the ability to schedule both worker and scheduler.

Use the [browser installer guide](BROWSER-INSTALLATION.md) to authorize setup. If a configuration change resets the session, retrieve a fresh code through the same private operator channel and continue with the saved database settings. Use [backup and recovery](BACKUP-RECOVERY.md) before upgrading.
