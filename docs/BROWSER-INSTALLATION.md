# Browser installation

Use this procedure for an isolated installation with synthetic data. Production releases and live payments are on hold. See the [cPanel guide](CPANEL.md), [VPS guide](VPS.md), and [web-server layouts](DEPLOYMENT.md).

## Before first web access

- Use a reviewed deployment bundle with `vendor/autoload.php`, `public/build/manifest.json`, and the assets referenced by the manifest. The source ZIP does not bundle Composer dependencies. Build or obtain the complete bundle before uploading it to a host without a terminal. Composer and Node are unnecessary on the hosting server when the bundle is complete.
- Verify the **web** PHP runtime is 8.2 or newer and meets the package's platform checks. Enable PDO and PDO MySQL, OpenSSL, mbstring, tokenizer, JSON, cURL, fileinfo, XML (including DOM), ctype, bcmath, iconv, and native PHP sessions. Use a dedicated MySQL or MariaDB schema and a schema-scoped user with the privileges needed for migrations. Use a loopback database by default. Remote databases require explicit preconfiguration and separate validation.
- Serve `public/` as the document root or as a verified public-only mount. Serve static assets such as `public/favicon.ico` directly without forwarding them through `index.php` into the standalone installer. Use the canonical HTTPS address, including any mount prefix, with no `/public` suffix. Plain HTTP is for loopback development only. If TLS terminates at a proxy, have the host validate the forwarded scheme, trusted peers, and origin access. Restrict setup access to authorized operators at the hosting boundary where possible.
- Keep `.env`, the application code, installer state, private file sessions, and logs outside public serving paths, including aliases and the public storage disk. Test isolation with harmless canaries before entering any credentials. Remove the canaries and any uploaded archive after checking. Keep Laravel debug mode and PHP error display off, and verify that logs, proxies, WAFs, and monitoring omit setup request bodies, credentials, cookies, and exception arguments.

## Private filesystem setup

**Linux/POSIX.** The web PHP identity must own the setup directories and files and be able to create and atomically replace files, set private modes, and use exclusive `flock` locking on the filesystem. Use `0700` for `storage/` and `storage/framework/sessions/`. Keep the application root (parent of `.env`) and parents of other private setup files free of group and other write permissions. Existing private setup files and `.env` must be real regular files with mode `0600`. Setup and session paths must be real directories. Protect higher ancestors from untrusted writes. Allow the web server to read and traverse public assets as needed. Give PHP the required write access to `bootstrap/cache/` and runtime storage without applying recursive group-write permissions.

**Windows.** Use a local NTFS filesystem. Before the first request, configure and verify the ACLs on `storage/`, `storage/framework/sessions/`, the directory containing `.env`, and any existing private setup files. Use only the actual PHP worker identity, local Administrators, and SYSTEM as trusted principals in these private ACLs. Grant the PHP identity explicit access sufficient for its writes and ACL inspection, with restrictive inheritance for created files. Avoid reparse points and links along those paths. The Windows runtime needs `proc_open`, Windows PowerShell at the standard system path, and a PHP identity allowed to invoke it for ACL inspection. If the host cannot support those checks, use a compatible deployment. For POSIX the installer uses filesystem permissions and does not require shell commands or PHP process execution for setup.

## Standalone wizard

1. Open the deployment base URL or `/install.php` under its URL prefix. The shipped front controller routes a fresh install to the standalone wizard. Complete the requirements and routing checks.
2. Sign in separately to your hosting account or operating system. Open `storage/installer-setup-token` with a private shell or the authenticated hosting File Manager. Copy the 64-character code **before the first colon** and enter it in the wizard's setup authorization field. Keep it out of URLs, support messages, screenshots, logs, and public files. The database password is a separate credential.
3. The code expires after one hour by default. Redeeming it rotates it and issues a server-side grant bound to that browser session and the new code generation. That grant also expires after one hour by default and can end sooner if the session disappears or the generation changes. Reopen the wizard and re-read the file when you need current proof.
4. Submit the schema credentials and canonical application URL. The wizard tests the connection, saves private configuration, runs database migrations when you choose to proceed, then asks you to create the first administrator.
5. After completion, use the displayed login URL. Confirm that opening the standalone setup endpoint returns HTTP 403. The wizard writes `storage/installed`, retires setup proof, and uses the installed-state checks to prevent re-entry. Public merchant registration starts closed.

## Laravel browser routes

A fresh deployment through the shipped front controller uses the standalone wizard even when you open `/install`. The Laravel setup routes were exercised in a separate local harness that bootstrapped Laravel directly. Keep the shipped entry point for normal installation.

For a maintainer testing the Laravel routes in an isolated harness, start at its `/install` entry, complete the checks, and authorize using the independently retrieved code. After saving database settings, the wizard returns to the authorization form. Read the current code from private storage again and submit it there. The wizard continues to migrations with the saved settings when the connection is valid. A completed Laravel installer is guarded and redirects away from setup.

## Troubleshooting and recovery

| Symptom | Action |
| --- | --- |
| Setup starts with HTTP 503 | Check the web PHP identity, private file and directory permissions, filesystem locks, native PHP file sessions, and private paths. On Windows, confirm PowerShell ACL inspection works under the web PHP identity. On shared hosting ask the provider to correct ownership or session settings outside your control. |
| Code rejected or browser session lost | For the standalone installer, reopen `/install.php` at the same canonical HTTPS address and prefix. If necessary, start a new browser session. Re-read the current code from private storage and authorize. A valid, previously saved database configuration can be resumed with fresh authorization. |
| HTTP 429 during authorization | Wait for the indicated retry period before submitting the current code. Attempts from behind a shared proxy can share a retry limit. |
| A form loses its session or fails CSRF | Check consistent HTTPS, hostname and mount prefix, cookie delivery, and the private session directory across requests. Restart from the installer start page and authorize again after correcting the deployment. |
| Migration fails or setup is interrupted | Check private logs and verify the connection, schema privileges, and server timeouts. Keep `.env`, setup markers, and the database in place. Reopen the setup entry point you used and authorize again to resume incomplete installation. |
| The installer reports completion or stays locked | Use the login page or the site's administrative recovery process. Preserve `storage/installed`, `.env`, and the database. |
| Source files or a private canary are reachable over HTTP | Close setup access and correct every serving layer, then repeat the isolation checks before submitting credentials. |

If disk permissions, private operator access, or the required hosting controls are unavailable, the plan cannot securely run this installer.
