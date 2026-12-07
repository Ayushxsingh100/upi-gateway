import { randomBytes } from 'node:crypto';
import { spawn, spawnSync } from 'node:child_process';
import { closeSync, existsSync, mkdirSync, openSync, readFileSync, realpathSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { join } from 'node:path';
import { fileURLToPath } from 'node:url';
import { setTimeout as delay } from 'node:timers/promises';

const repo = fileURLToPath(new URL('../../../', import.meta.url));
const lab = join(repo, '.local-snapshot', 'phase-01');
const root = join(lab, 'worktree');
const php = join(lab, 'tools', 'php', 'php.exe');
const mysqlBin = process.env.PHASE01_MYSQL_BIN || 'C:/Program Files/MySQL/MySQL Server 8.4/bin';
const mysql = join(mysqlBin, 'mysql.exe');
const mysqld = join(mysqlBin, 'mysqld.exe');
const data = join(lab, 'mysql');
const log = join(lab, 'mysql-run.log');

if (!existsSync(join(root, '.phase01-index')) || !existsSync(join(root, 'vendor', 'autoload.php'))
    || !existsSync(php) || !existsSync(mysql) || !existsSync(mysqld)) {
  throw new Error('Provision a clean lab from the reviewed Git index. See engineering/phase-01.1/PRIVATE_BASELINE_SETUP.md.');
}
if (realpathSync(lab) !== lab.replace(/[\\/]$/, '') && process.platform === 'win32') {
  throw new Error('Phase 1 lab must be a local workspace directory, without a symlink.');
}
if (realpathSync(root) !== join(realpathSync(lab), 'worktree') || existsSync(join(root, '.env'))) {
  throw new Error('Refusing to boot outside the clean lab copy or with an ambient .env file.');
}
writeFileSync(join(root, '.phase01-isolated'), 'Isolated synthetic fixtures only\n');
const noNetwork = [
  'curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create',
  'socket_connect', 'gethostbyname', 'gethostbynamel', 'dns_get_record', 'exec', 'shell_exec', 'system',
  'passthru', 'popen', 'proc_open', 'mail',
].join(',');
const runtime = ['-d', 'allow_url_fopen=0', '-d', 'disable_functions='+noNetwork];
const baseEnv = Object.fromEntries(Object.entries(process.env).filter(([key]) =>
  /^(SystemRoot|ComSpec|Path|TEMP|TMP|WINDIR|USERPROFILE)$/i.test(key)));
const env = {
  ...baseEnv,
  APP_ENV: 'testing', APP_DEBUG: 'false', APP_URL: 'http://127.0.0.1',
  APP_KEY: 'base64:'+randomBytes(32).toString('base64'),
  DB_CONNECTION: 'mysql', DB_HOST: '127.0.0.1', DB_URL: '', DB_SOCKET: '',
  CACHE_STORE: 'array', SESSION_DRIVER: 'array', QUEUE_CONNECTION: 'database',
  FILESYSTEM_DISK: 'local', LOG_CHANNEL: 'single', MAIL_MAILER: 'array',
};
const invoke = (command, args, options = {}) => spawnSync(command, args, {
  cwd: root, env, encoding: 'utf8', windowsHide: true, ...options,
});
function step(args, allowLocalProcesses = false) {
  // Installer ACL checks and disposable race fixtures can create local processes. Network
  // transports stay disabled, and the provider/database suite stays process-free.
  const restrictions = allowLocalProcesses
    ? ['-d', 'allow_url_fopen=0', '-d', 'disable_functions='+noNetwork.split(',').filter(name => name !== 'proc_open').join(',')]
    : runtime;
  const result = invoke(php, [...restrictions, ...args]);
  process.stdout.write(result.stdout ?? '');
  process.stderr.write(result.stderr ?? '');
  if (result.status !== 0) throw new Error('PHP step failed: '+args.join(' '));
}
const runConcurrency = process.argv.includes('--concurrency');
if (runConcurrency && (process.argv.includes('--no-db') || !process.argv.includes('--phase11'))) {
  throw new Error('--concurrency requires --phase11 and the disposable database.');
}
const cases = [join(repo, 'engineering', 'phase-01', 'tests', 'run.php'), root];
if (process.argv.includes('--phase11')) cases.push('--phase11');
if (process.argv.includes('--no-db')) {
  step(cases);
  process.exit(0);
}

if (!existsSync(join(data, 'mysql'))) {
  mkdirSync(data, { recursive: true });
  const init = invoke(mysqld, ['--no-defaults', '--initialize-insecure', '--datadir='+data, '--console']);
  if (init.status !== 0) throw new Error('MySQL disposable data directory initialization failed.');
}
if (realpathSync(data) !== join(realpathSync(lab), 'mysql')) throw new Error('Unexpected MySQL data directory.');

const listener = createServer();
await new Promise((resolve, reject) => listener.once('error', reject).listen(0, '127.0.0.1', resolve));
const port = listener.address().port;
await new Promise((resolve, reject) => listener.close(error => error ? reject(error) : resolve()));
const pidFile = join(lab, 'mysql-'+randomBytes(6).toString('hex')+'.pid');
const fd = openSync(log, 'a');
const server = spawn(mysqld, [
  '--no-defaults', '--bind-address=127.0.0.1', '--port='+port, '--datadir='+data,
  '--pid-file='+pidFile, '--mysqlx=OFF', '--skip-log-bin', '--console',
], { cwd: lab, env: baseEnv, windowsHide: true, stdio: ['ignore', fd, fd] });
closeSync(fd);
const closed = new Promise(resolve => server.once('close', resolve));
let spawnError;
server.once('error', error => { spawnError = error; });
const localMysql = ['--no-defaults', '--protocol=TCP', '-h127.0.0.1', '-P'+port, '-uroot',
  '--connect-timeout=1', '--batch', '--skip-column-names'];
const dbName = 'phase01_'+randomBytes(6).toString('hex');
const dbUser = 'phase01_'+randomBytes(6).toString('hex');
const password = randomBytes(24).toString('hex');
let created = false;
let verified = false;
try {
  for (let attempt = 0; attempt < 45; attempt++) {
    if (spawnError || server.exitCode !== null) break;
    if (!existsSync(pidFile) || !/^\d+$/.test(readFileSync(pidFile, 'utf8').trim())) {
      await delay(350);
      continue;
    }
    const result = invoke(mysql, [...localMysql, '-e', 'SELECT @@datadir, @@pid_file, @@version']);
    if (result.status === 0) {
      const [directory, pid, version] = result.stdout.trim().split('\t');
      if (realpathSync(directory) !== realpathSync(data) || realpathSync(pid) !== realpathSync(pidFile)) {
        throw new Error('Refusing to use a MySQL instance other than the disposable child.');
      }
      console.log('Disposable MySQL '+version+' verified on loopback.');
      verified = true;
      break;
    }
    await delay(350);
  }
  if (!verified) throw new Error('Disposable MySQL did not become ready; inspect the local mysql-run.log.');
  const provision = invoke(mysql, localMysql, {
    input: "CREATE DATABASE "+dbName+"; CREATE USER '"+dbUser+"'@'localhost' IDENTIFIED BY '"+password+
      "'; GRANT ALL ON "+dbName+".* TO '"+dbUser+"'@'localhost';",
  });
  if (provision.status !== 0) throw new Error('MySQL test schema or scoped account could not be provisioned.');
  created = true;
  Object.assign(env, { DB_PORT: String(port), DB_DATABASE: dbName, DB_USERNAME: dbUser, DB_PASSWORD: password });
  step(['artisan', 'migrate', '--force', '--no-interaction']);
  step(['artisan', 'migrate:rollback', '--step=1', '--force', '--no-interaction']);
  step(['artisan', 'migrate', '--force', '--no-interaction']);
  step(['artisan', 'route:list', '--except-vendor']);
  step(['artisan', 'schedule:list']);
  step([join(repo, 'engineering', 'phase-01', 'tests', 'smoke.php'), root], true);
  step([...cases, '--mysql']);
  if (process.argv.includes('--phase21')) {
    step([join(repo, 'engineering', 'phase-01', 'tests', 'installer-hardening.php'), root], true);
  }
  if (runConcurrency) {
    env.PHASE3_DISPOSABLE_DB_CONFIRM = '1';
    for (const fixture of ['idempotency', 'webhook', 'rotation', 'write-limit']) {
      step([join(root, 'engineering', 'phase-01.1', 'concurrency', fixture + '.php'), root], true);
    }
  }
} finally {
  if (created) {
    const cleanup = invoke(mysql, localMysql, { input: "DROP DATABASE "+dbName+"; DROP USER '"+dbUser+"'@'localhost';" });
    if (cleanup.status !== 0) console.error('Disposable schema/account cleanup failed; inspect the lab database.');
  }
  if (server.exitCode === null && !spawnError) {
    if (verified) {
      invoke(mysql, localMysql, { input: 'SHUTDOWN;' });
      if (server.exitCode === null) await Promise.race([closed, delay(3000)]);
    }
    if (server.exitCode === null) server.kill();
  }
  await Promise.race([closed, delay(3000)]);
}
