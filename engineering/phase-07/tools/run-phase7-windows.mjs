import { randomBytes } from 'node:crypto';
import { spawn, spawnSync } from 'node:child_process';
import { closeSync, existsSync, lstatSync, mkdirSync, openSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { join, resolve } from 'node:path';
import { setTimeout as delay } from 'node:timers/promises';

function parseArgs(argv) {
  const opts = { positional: [] };
  for (let i = 0; i < argv.length; i++) {
    const arg = argv[i];
    if (arg.startsWith('--')) {
      const [k, v] = arg.slice(2).split('=', 2);
      opts[k] = v ?? (argv[i + 1] && !argv[i + 1].startsWith('--') ? argv[++i] : '1');
    } else {
      opts.positional.push(arg);
    }
  }
  return opts;
}

function findExecutable(explicit, envNames, pathCmd, fallbacks = []) {
  const candidates = [];
  if (explicit) candidates.push(explicit);
  for (const name of envNames) {
    if (process.env[name]) candidates.push(process.env[name]);
  }
  if (pathCmd) {
    const which = spawnSync(process.platform === 'win32' ? 'where.exe' : 'which', [pathCmd], { encoding: 'utf8', windowsHide: true });
    if (which.status === 0 && which.stdout.trim()) {
      for (const line of which.stdout.trim().split(/\r?\n/)) candidates.push(line.trim());
    }
  }
  candidates.push(...fallbacks);
  for (const item of candidates) {
    if (!item || !existsSync(item)) continue;
    const st = lstatSync(item);
    if (!st.isSymbolicLink() && st.isFile()) return realpathSync(item);
  }
  throw new Error(`Required executable not found or invalid (${envNames.join('/')}). Supply --${envNames[0].toLowerCase().includes('php') ? 'php' : 'mysql-bin'} cleanly.`);
}

function findMysqlBinDir(explicit, envNames, fallbacks = []) {
  const candidates = [];
  if (explicit) candidates.push(explicit);
  for (const name of envNames) {
    if (process.env[name]) candidates.push(process.env[name]);
  }
  const which = spawnSync('where.exe', ['mysqld.exe'], { encoding: 'utf8', windowsHide: true });
  if (which.status === 0 && which.stdout.trim()) {
    candidates.push(join(which.stdout.trim().split(/\r?\n/)[0].trim(), '..'));
  }
  candidates.push(...fallbacks);
  for (const dir of candidates) {
    if (!dir || !existsSync(dir)) continue;
    const real = realpathSync(dir);
    if (['mysql.exe', 'mysqld.exe', 'mysqldump.exe'].every(bin => existsSync(join(real, bin)))) {
      return real;
    }
  }
  throw new Error('Required MySQL 8.4 binaries (mysql.exe, mysqld.exe, mysqldump.exe) not found. Set UPI_PHASE07_MYSQL_BIN or pass --mysql-bin.');
}

const opts = parseArgs(process.argv.slice(2));
const [rawWorktree, rawEvDir] = opts.positional;
if (!rawWorktree || !rawEvDir) {
  throw new Error('Usage: node run-phase7-windows.mjs <worktree> <evidenceDir> [--php=...] [--mysql-bin=...] [--candidate-sha=...] [--phase01-lab=...]');
}

// Reject unsafe working directories, symlinks, ambient .env files, or prebuilt caches.
if (lstatSync(rawWorktree).isSymbolicLink()) {
  throw new Error('Refusing symlinked worktree directory.');
}
const worktree = realpathSync(rawWorktree);
if (resolve(rawWorktree) !== worktree) {
  throw new Error('Refusing non-canonical or reparse-point worktree path.');
}
for (const forbidden of ['.env', '.env.local', '.env.production', 'bootstrap/cache/config.php', 'bootstrap/cache/routes-v7.php']) {
  if (existsSync(join(worktree, forbidden))) {
    throw new Error(`Refusing unsafe workspace artifact: ${forbidden} must not exist before isolated tests.`);
  }
}
for (const sensitiveKey of ['DB_PASSWORD', 'DB_DATABASE', 'DB_HOST', 'DB_URL', 'APP_KEY', 'PAYTM_MERCHANT_KEY', 'PHONEPE_CLIENT_SECRET']) {
  if (process.env[sensitiveKey]) {
    throw new Error(`Refusing host ambient sensitive environment variable: ${sensitiveKey}`);
  }
}
if (!existsSync(join(worktree, 'vendor', 'autoload.php'))) {
  throw new Error('Missing vendor/autoload.php inside candidate worktree.');
}

const gitHead = spawnSync('git', ['-C', worktree, 'rev-parse', 'HEAD'], { encoding: 'utf8', windowsHide: true });
if (gitHead.status !== 0) throw new Error('Candidate worktree is not a valid Git checkout.');
const actualSha = gitHead.stdout.trim();
const gitTree = spawnSync('git', ['-C', worktree, 'rev-parse', 'HEAD^{tree}'], { encoding: 'utf8', windowsHide: true }).stdout.trim();
const gitDirty = spawnSync('git', ['-C', worktree, 'status', '--porcelain', '--untracked-files=no'], { encoding: 'utf8', windowsHide: true }).stdout.trim();
const workingTreeClean = gitDirty.length === 0;
if (!workingTreeClean && !opts['allow-dirty']) {
  throw new Error('Refusing candidate worktree with uncommitted tracked edits (pass --allow-dirty explicitly if intended):\n' + gitDirty);
}
if (opts['candidate-sha'] && actualSha !== opts['candidate-sha']) {
  throw new Error(`Candidate SHA mismatch: expected ${opts['candidate-sha']}, got ${actualSha}`);
}

mkdirSync(rawEvDir, { recursive: true });
if (lstatSync(rawEvDir).isSymbolicLink()) throw new Error('Refusing symlinked evidence directory.');
const evDir = realpathSync(rawEvDir);

const php = findExecutable(opts.php, ['UPI_PHASE07_PHP_BIN', 'PHP_BINARY'], 'php.exe', [
  join(worktree, '.local-snapshot/phase-01/tools/php/php.exe'),
]);
const mysqlBin = findMysqlBinDir(opts['mysql-bin'], ['UPI_PHASE07_MYSQL_BIN', 'PHASE01_MYSQL_BIN'], [
  'C:/Program Files/MySQL/MySQL Server 8.4/bin',
]);
const mysql = join(mysqlBin, 'mysql.exe');
const mysqld = join(mysqlBin, 'mysqld.exe');
const mysqldump = join(mysqlBin, 'mysqldump.exe');

const data = join(evDir, 'mysql-data');
const log = join(evDir, 'mysql-run.log');
mkdirSync(data, { recursive: true });

writeFileSync(join(worktree, '.phase07-isolated'), 'Isolated Phase 7 synthetic run\n');
writeFileSync(join(worktree, '.phase01-isolated'), 'Isolated Phase 1 synthetic run\n');

const noNetwork = [
  'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create',
  'socket_connect', 'gethostbyname', 'gethostbynamel', 'dns_get_record', 'exec', 'shell_exec', 'system',
  'passthru', 'popen', 'proc_open', 'mail',
].join(',');
const baseEnv = Object.fromEntries(Object.entries(process.env).filter(([k]) =>
  /^(SystemRoot|ComSpec|Path|TEMP|TMP|WINDIR|USERPROFILE)$/i.test(k)));
const env = {
  ...baseEnv,
  APP_ENV: 'testing', APP_DEBUG: 'false', APP_URL: 'http://127.0.0.1',
  APP_KEY: 'base64:' + randomBytes(32).toString('base64'),
  DB_CONNECTION: 'mysql', DB_HOST: '127.0.0.1', DB_URL: '', DB_SOCKET: '',
  CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'database',
  FILESYSTEM_DISK: 'local', LOG_CHANNEL: 'single', MAIL_MAILER: 'array',
  PHASE3_DISPOSABLE_DB_CONFIRM: '1',
};

const invoke = (cmd, args, cmdOpts = {}) => spawnSync(cmd, args, { cwd: worktree, env, encoding: 'utf8', windowsHide: true, timeout: 360000, ...cmdOpts });
const results = {
  candidate_sha: actualSha,
  source_tree_hash: gitTree,
  working_tree_clean: workingTreeClean,
  php_binary: php,
  mysql_bin_dir: mysqlBin,
  network_isolation: {
    os_network_containment: false,
    runtime_enforcement: 'php_allow_url_fopen_0_disable_functions_and_http_preventStrayRequests',
    note: 'PHP disable_functions restricts PHP transports in-process only and does not establish OS-level Windows firewall containment; Alpine QEMU staging provides OS egress isolation.',
  },
  steps: {},
};

function step(label, args, allowProc = false) {
  const dis = allowProc ? noNetwork.split(',').filter(n => n !== 'proc_open').join(',') : noNetwork;
  const res = invoke(php, ['-d', 'allow_url_fopen=0', '-d', 'disable_functions=' + dis, ...args]);
  writeFileSync(join(evDir, label + '.stdout.txt'), res.stdout ?? '');
  writeFileSync(join(evDir, label + '.stderr.txt'), res.stderr ?? '');
  console.log(`${label}: exit=${res.status}`);
  results.steps[label] = { exit_code: res.status };
  if (res.status !== 0) throw new Error(`${label} failed (${res.status}): ${res.stderr}`);
  return res.stdout ?? '';
}

function nodeStep(label, args, extraEnv = {}) {
  const res = spawnSync(process.execPath, ['--test', ...args], { cwd: worktree, env: { ...baseEnv, ...extraEnv }, encoding: 'utf8', windowsHide: true, timeout: 60000 });
  writeFileSync(join(evDir, label + '.stdout.txt'), res.stdout ?? '');
  writeFileSync(join(evDir, label + '.stderr.txt'), res.stderr ?? '');
  console.log(`${label}: exit=${res.status}`);
  results.steps[label] = { exit_code: res.status };
  if (res.status !== 0) throw new Error(`${label} failed (${res.status}): ${res.stderr}`);
  return res.stdout ?? '';
}

const init = invoke(mysqld, ['--no-defaults', '--initialize-insecure', '--datadir=' + data, '--console']);
if (init.status !== 0) throw new Error('MySQL init failed: ' + init.stderr);

const listener = createServer();
await new Promise((res, rej) => listener.once('error', rej).listen(0, '127.0.0.1', res));
const port = listener.address().port;
await new Promise((res, rej) => listener.close(e => e ? rej(e) : res()));

const pidFile = join(evDir, 'mysql.pid');
const fd = openSync(log, 'a');
const server = spawn(mysqld, [
  '--no-defaults', '--bind-address=127.0.0.1', '--port=' + port, '--datadir=' + data,
  '--pid-file=' + pidFile, '--mysqlx=OFF', '--skip-log-bin', '--console',
], { cwd: evDir, env: baseEnv, windowsHide: true, stdio: ['ignore', fd, fd] });
closeSync(fd);
const closed = new Promise(r => server.once('close', r));
const localMysql = ['--no-defaults', '--protocol=TCP', '-h127.0.0.1', '-P' + port, '-uroot', '--connect-timeout=2', '--batch', '--skip-column-names'];
const dbName = 'phase01_' + randomBytes(6).toString('hex');
const restoreDb = 'phase07_restore_' + randomBytes(6).toString('hex');
const dbUser = 'phase01_' + randomBytes(6).toString('hex');
const password = randomBytes(24).toString('hex');
let verified = false;
let provisioned = false;
try {
  for (let i = 0; i < 45; i++) {
    if (server.exitCode !== null) break;
    if (!existsSync(pidFile)) { await delay(350); continue; }
    const check = invoke(mysql, [...localMysql, '-e', 'SELECT @@datadir, @@version']);
    if (check.status === 0) {
      const [dir, ver] = check.stdout.trim().split('\t');
      if (realpathSync(dir) !== realpathSync(data)) throw new Error('Unexpected MySQL datadir');
      console.log('Disposable MySQL ' + ver + ' ready on port ' + port);
      results.mysql_version = ver;
      verified = true;
      break;
    }
    await delay(350);
  }
  if (!verified) throw new Error('MySQL did not become ready');
  const prov = invoke(mysql, localMysql, {
    input: `CREATE DATABASE ${dbName}; CREATE DATABASE ${restoreDb}; CREATE USER '${dbUser}'@'127.0.0.1' IDENTIFIED BY '${password}'; GRANT ALL ON ${dbName}.* TO '${dbUser}'@'127.0.0.1'; GRANT ALL ON ${restoreDb}.* TO '${dbUser}'@'127.0.0.1';`,
  });
  if (prov.status !== 0) throw new Error('Provision failed: ' + prov.stderr);
  provisioned = true;
  Object.assign(env, { DB_PORT: String(port), DB_DATABASE: dbName, DB_USERNAME: dbUser, DB_PASSWORD: password });

  step('migrate', ['artisan', 'migrate', '--force', '--no-interaction']);
  step('rollback', ['artisan', 'migrate:rollback', '--step=3', '--force', '--no-interaction']);
  step('reapply', ['artisan', 'migrate', '--force', '--no-interaction']);
  step('smoke', [join(worktree, 'engineering/phase-01/tests/smoke.php'), worktree], true);
  step('suite', [join(worktree, 'engineering/phase-07/tests/run.php'), worktree]);
  step('installer_hardening', [join(worktree, 'engineering/phase-01/tests/installer-hardening.php'), worktree], true);
  for (const scenario of ['idempotency', 'webhook', 'rotation', 'write-limit']) {
    step('concurrency_' + scenario, [join(worktree, 'engineering/phase-01.1/concurrency/' + scenario + '.php'), worktree], true);
  }
  step('concurrency_payment_verification_race', [join(worktree, 'engineering/phase-07/concurrency/payment-verification-race.php'), worktree], true);
  step('dependency_bounded', [join(worktree, 'engineering/phase-01.1/tests/dependency-bounded.php'), worktree]);

  const benchPath = join(evDir, 'benchmarks.json');
  step('benchmark_recovery', [join(worktree, 'engineering/phase-07/tests/benchmark-and-recovery.php'), worktree, benchPath]);
  if (!existsSync(benchPath)) throw new Error('benchmarks.json was not written');

  nodeStep('node_fixtures', [join(worktree, 'engineering/phase-01/tests/fixtures.test.mjs')]);
  nodeStep('node_dependency_candidate', [join(worktree, 'engineering/phase-07/tests/dependency-lock.test.mjs')], { UPI_CANDIDATE_ROOT: worktree });
  if (opts['phase01-lab'] && existsSync(join(opts['phase01-lab'], 'engineering/phase-01.1/tests/dependency.test.mjs'))) {
    nodeStep('node_dependency_original', [join(opts['phase01-lab'], 'engineering/phase-01.1/tests/dependency.test.mjs')]);
  }

  // Backup & restore rehearsal (all 9 required financial/audit record classes + APP_KEY decryption verification)
  const seedOut = step('seed_dr', ['-r', `
    require '${worktree.replaceAll('\\', '/')}/vendor/autoload.php';
    $app = require '${worktree.replaceAll('\\', '/')}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $u = App\\Models\\User::create(['name'=>'DR Owner','email'=>'dr@example.invalid','password'=>'Synthetic-DR-Pass-1!']);
    $u->forceFill(['webhook_secret'=>'whsec_synthetic_dr_00001'])->save();
    $a = new App\\Models\\PaymentAccount;
    $a->forceFill(['user_id'=>$u->id,'provider'=>'manual','label'=>'DR Account','upi_id'=>'dr@invalid','payee_name'=>'DR Payee','credentials'=>['stage_secret'=>'CANARY-DR-SECRET-99'],'is_active'=>true])->save();
    $o = app(App\\Services\\OrderService::class)->create($u,['amount'=>'42.50','client_order_id'=>'dr-order-1'],App\\Models\\Order::SANDBOX);
    app(App\\Services\\OrderService::class)->simulateSandbox($o,'success');
    $ob = Illuminate\\Support\\Facades\\DB::table('webhook_outbox')->where('order_id',$o->id)->first();
    Illuminate\\Support\\Facades\\DB::table('order_idempotency_keys')->insert(['user_id'=>$u->id,'environment'=>'sandbox','request_key'=>'dr-idem-key-1','request_digest'=>hash('sha256','dr-idem-body'),'order_id'=>$o->id]);
    $logId = Illuminate\\Support\\Facades\\DB::table('webhook_logs')->insertGetId(['order_id'=>$o->id,'event'=>$ob->event,'event_id'=>$ob->event_id,'url'=>'https://receiver.example.invalid/dr','payload'=>$ob->payload,'response_code'=>200,'success'=>true,'attempt'=>1,'created_at'=>now(),'updated_at'=>now()]);
    Illuminate\\Support\\Facades\\DB::table('archived_webhook_logs')->insert(['id'=>$logId,'order_id'=>$o->id,'event'=>$ob->event,'event_id'=>$ob->event_id,'url'=>'https://receiver.example.invalid/dr','payload'=>$ob->payload,'response_code'=>200,'success'=>true,'attempt'=>1,'created_at'=>now(),'updated_at'=>now()]);
    Illuminate\\Support\\Facades\\DB::table('archived_webhook_payloads')->insert(['event_id'=>$ob->event_id,'order_id'=>$o->id,'payload'=>$ob->payload,'archived_at'=>now()]);
    echo json_encode(['order_no'=>$o->order_no,'account_id'=>$a->id,'user_id'=>$u->id,'event_id'=>$ob->event_id]);
  `]);
  const drSeed = JSON.parse(seedOut.trim());
  const dumpStart = Date.now();
  const dumpRes = invoke(mysqldump, ['--no-defaults', '--protocol=TCP', '-h127.0.0.1', '-P' + port, '-uroot', '--single-transaction', '--skip-lock-tables', dbName]);
  if (dumpRes.status !== 0) throw new Error('mysqldump failed: ' + dumpRes.stderr);
  const dumpMs = Date.now() - dumpStart;

  const restStart = Date.now();
  const restRes = invoke(mysql, [...localMysql, restoreDb], { input: dumpRes.stdout });
  if (restRes.status !== 0) throw new Error('mysql restore failed: ' + restRes.stderr);
  const restMs = Date.now() - restStart;

  env.DB_DATABASE = restoreDb;
  const verOut = step('verify_dr', ['-r', `
    require '${worktree.replaceAll('\\', '/')}/vendor/autoload.php';
    $app = require '${worktree.replaceAll('\\', '/')}/bootstrap/app.php';
    $app->make(Illuminate\\Contracts\\Console\\Kernel::class)->bootstrap();
    $u = App\\Models\\User::findOrFail(${drSeed.user_id});
    $o = App\\Models\\Order::where('order_no', '${drSeed.order_no}')->firstOrFail();
    $a = App\\Models\\PaymentAccount::findOrFail(${drSeed.account_id});
    if ($o->status !== 'paid' || ($a->credentials['stage_secret'] ?? null) !== 'CANARY-DR-SECRET-99') exit(4);
    if ($u->webhook_secret !== 'whsec_synthetic_dr_00001') exit(5);
    $idem = Illuminate\\Support\\Facades\\DB::table('order_idempotency_keys')->where('order_id',$o->id)->count();
    $outbox = Illuminate\\Support\\Facades\\DB::table('webhook_outbox')->where('order_id',$o->id)->count();
    $logs = Illuminate\\Support\\Facades\\DB::table('webhook_logs')->where('order_id',$o->id)->count();
    $archLogs = Illuminate\\Support\\Facades\\DB::table('archived_webhook_logs')->where('order_id',$o->id)->count();
    $archPayloads = Illuminate\\Support\\Facades\\DB::table('archived_webhook_payloads')->where('event_id','${drSeed.event_id}')->count();
    $migs = Illuminate\\Support\\Facades\\DB::table('migrations')->count();
    if ($idem < 1 || $outbox < 1 || $logs < 1 || $archLogs < 1 || $archPayloads < 1 || $migs < 28) exit(6);
    echo json_encode(['merchant_id'=>$u->id,'status'=>$o->status,'amount'=>$o->amount,'payment_account_id'=>$a->id,'idempotency_keys'=>$idem,'outbox'=>$outbox,'webhook_logs'=>$logs,'archived_logs'=>$archLogs,'archived_payloads'=>$archPayloads,'migrations'=>$migs]);
  `]);
  const drReport = { dump_ms: dumpMs, restore_ms: restMs, dump_bytes: Buffer.byteLength(dumpRes.stdout), verified: JSON.parse(verOut.trim()) };
  writeFileSync(join(evDir, 'dr-rehearsal.json'), JSON.stringify(drReport, null, 2) + '\n');
  writeFileSync(join(evDir, 'launcher-summary.json'), JSON.stringify(results, null, 2) + '\n');
  console.log('DR_REHEARSAL', JSON.stringify(drReport));
} finally {
  if (verified && provisioned) {
    invoke(mysql, localMysql, { input: `DROP DATABASE IF EXISTS ${dbName}; DROP DATABASE IF EXISTS ${restoreDb}; DROP USER IF EXISTS '${dbUser}'@'127.0.0.1';` });
  }
  if (verified) {
    invoke(mysql, localMysql, { input: 'SHUTDOWN;' });
    await Promise.race([closed, delay(8000)]);
  }
  if (server.exitCode === null) {
    server.kill();
    await Promise.race([closed, delay(3000)]);
  }
  rmSync(join(worktree, '.phase07-isolated'), { force: true });
  rmSync(join(worktree, '.phase01-isolated'), { force: true });
  try {
    rmSync(data, { recursive: true, force: true, maxRetries: 10, retryDelay: 400 });
  } catch (cleanupErr) {
    console.warn('Warning cleaning temporary mysql-data:', cleanupErr.message);
  }
}
