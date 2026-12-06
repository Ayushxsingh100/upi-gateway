# Application key rotation

Laravel uses the application key for encrypted merchant API and webhook secrets, payment-account credentials, sessions, and encrypted cookies. Previous keys allow Laravel to read older ciphertext. Reading a persistent credential leaves its ciphertext in place.

1. Prepare and test recovery from a restricted database backup. Keep the corresponding key material in separate private storage. Record which keys each retained backup needs.
2. Coordinate the change across application instances and workers. Keep earlier keys in `APP_PREVIOUS_KEYS` while records can still depend on them. Refresh cached configuration and restart long-running workers so each process uses the intended keys.
3. Before retirement, pause writes, resolve any database replica lag and run `php artisan credentials:verify-active-key` against the primary database. The command reads stored credentials, reports aggregate counts and exits unsuccessfully if any value cannot decrypt with the active key alone. Retain previous keys if the command fails or the scan is interrupted.
4. Retire a key from running services only after the persistent credential check passes and you have accounted for sessions, cookies, in-flight work, all application instances, and retained backups. Keep the keys needed for old backups until those backups are retired or independently verified with their replacement keys.

If persistent values still require earlier keys, keep the fallback configured while arranging and verifying a controlled re-encryption. Treat an unexpected decryption failure as a recovery task. Restore the known configuration and matching key material before attempting further changes.
