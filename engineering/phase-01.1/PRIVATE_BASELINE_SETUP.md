# Offline development checks

Run from a reviewed Git checkout with Node.js 24.14.0, PowerShell and MySQL 8.4 binaries. Keep the independent original archive, credentials and local evidence outside version control. The development lab uses the reviewed index as its source.

- `powershell -NoProfile -File engineering/phase-01/tools/provision-windows.ps1` exports the reviewed index and installs pinned PHP/Composer and locked dependencies into the ignored lab. Use `-Offline` with previously verified tool archives and warmed package caches. Optional `-ComposerCache` and `-NpmCache` accept explicit cache directories.
- `node engineering/phase-01/tools/run-windows.mjs --phase11` runs Laravel smoke, migration and regression checks. Use `--no-db` for fake HTTP/format tests without a database server.
- `node --test engineering/phase-01/tests/fixtures.test.mjs engineering/phase-01.1/tests/dependency.test.mjs` checks the localhost receiver and locked lab dependencies.
- Add the opt-in flags --phase21 and --concurrency to run the installer cases and the four isolated process suites against the same disposable database. Concurrency requires --phase11. Run these checks before publishing a CI workflow. Record the exact reviewed index, database engine and suite results.
- For a frontend rebuild, enter the isolated lab worktree and run `npm.cmd run build --ignore-scripts`.

The runtime requires synthetic data and fake provider endpoints. Verify each target database is disposable before running migrations. Tests characterize the application against local fixtures.

[Engineering preservation](../phase-01.2/ENGINEERING_PRESERVATION.md)
