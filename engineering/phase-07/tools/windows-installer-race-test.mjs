import assert from 'node:assert/strict';
import { spawn, spawnSync } from 'node:child_process';
import { randomBytes } from 'node:crypto';
import { cpSync, existsSync, lstatSync, mkdirSync, openSync, readFileSync, readdirSync, realpathSync, rmSync, writeFileSync } from 'node:fs';
import { createServer } from 'node:net';
import { join, resolve } from 'node:path';
import { setTimeout as pause } from 'node:timers/promises';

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

const opts = parseArgs(process.argv.slice(2));
const [rawWorktree, rawRunDir] = opts.positional;
if (!rawWorktree || !rawRunDir) {
  throw new Error('Usage: node windows-installer-race-test.mjs <worktree> <runDir> [--php-dir=...] [--mysql-bin=...] [--nginx-dir=...] [--chrome=...] [--repeats=2]');
}

const repo = realpathSync(rawWorktree);
const outDir = resolve(rawRunDir);
mkdirSync(outDir, { recursive: true });
function resolveDir(explicit, envNames, candidates, requiredFile, label) {
  const list = [explicit, ...envNames.map(n => process.env[n]), ...candidates].filter(Boolean);
  for (const p of list) {
    if (existsSync(p) && existsSync(join(p, requiredFile))) return realpathSync(p);
  }
  throw new Error(`Required ${label} directory not found. Supply --${label.toLowerCase()} or ${envNames[0]}.`);
}
const phpFromPath = spawnSync('where.exe', ['php-cgi.exe'], { encoding: 'utf8', windowsHide: true }).stdout?.trim().split(/\r?\n/)[0];
const phpDir = resolveDir(opts['php-dir'], ['UPI_PHASE07_PHP_DIR'], [
  phpFromPath ? join(phpFromPath, '..') : null,
  join(repo, '.local-snapshot/phase-01/tools/php'),
], 'php-cgi.exe', 'php-dir');
const mysqlBin = resolveDir(opts['mysql-bin'], ['UPI_PHASE07_MYSQL_BIN', 'PHASE01_MYSQL_BIN'], [
  'C:/Program Files/MySQL/MySQL Server 8.4/bin',
], 'mysqld.exe', 'mysql-bin');
const nginxDir = resolveDir(opts['nginx-dir'], ['UPI_PHASE07_NGINX_DIR'], [
  join(repo, '.local-snapshot/phase-02.1-acceptance-lab/nginx-1.30.8'),
], 'nginx.exe', 'nginx-dir');
const chromeFromPath = opts.chrome || process.env.UPI_PHASE07_CHROME || 'C:/Program Files/Google/Chrome/Application/chrome.exe';
if (!existsSync(chromeFromPath)) throw new Error('Chrome binary not found; supply --chrome or UPI_PHASE07_CHROME.');
const chromium = realpathSync(chromeFromPath);
const repeats = Math.max(2, Number(opts.repeats || 2));
const vendorDir = join(repo, 'vendor');
if (!existsSync(join(vendorDir, 'autoload.php'))) throw new Error('Missing vendor/autoload.php in candidate worktree');

const sha = spawnSync('git', ['-C', repo, 'rev-parse', 'HEAD'], { encoding: 'utf8', windowsHide: true }).stdout.trim();
const run = join(outDir, 'installer-race-' + randomBytes(4).toString('hex'));
mkdirSync(run);
const children = [];
const secret = () => randomBytes(24).toString('hex');
const safeEnv = Object.fromEntries(Object.entries(process.env).filter(([name]) =>
  /^(systemroot|comspec|path|temp|tmp|windir|userprofile)$/i.test(name)));
const listen = '127.0.0.1';
const pSlash = path => path.replaceAll('\\', '/');
const disabled = ['curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create',
  'socket_connect', 'gethostbyname', 'gethostbynamel', 'dns_get_record', 'exec', 'shell_exec', 'system',
  'passthru', 'popen', 'mail'].join(',');

function checked(cmd, args, cmdOpts = {}) {
  const res = spawnSync(cmd, args, { env: safeEnv, encoding: 'utf8', windowsHide: true, ...cmdOpts });
  if (res.status !== 0) throw new Error(`Command failed ${cmd} (${res.status}) ${res.stderr || res.error || ''}`);
  return res.stdout.trim();
}
function start(cmd, args, label, env = safeEnv) {
  const fd = openSync(join(run, label + '.log'), 'a');
  const child = spawn(cmd, args, { cwd: run, env, windowsHide: true, stdio: ['ignore', fd, fd] });
  children.push(child);
  return child;
}
async function waitFor(fn, label, timeout = 85000) {
  const end = Date.now() + timeout;
  do {
    try { const value = await fn(); if (value) return value; } catch {}
    await pause(200);
  } while (Date.now() < end);
  throw new Error('Timed out waiting for ' + label);
}
async function port() {
  const server = createServer();
  await new Promise((done, error) => server.once('error', error).listen(0, listen, done));
  const number = server.address().port;
  await new Promise(done => server.close(done));
  return number;
}
const fastcgi = (script, upstream) => `include "${pSlash(join(nginxDir, 'conf/fastcgi_params'))}";
    fastcgi_param SCRIPT_FILENAME ${script}; fastcgi_pass 127.0.0.1:${upstream}; fastcgi_read_timeout 180s;`;
const serial = value => JSON.stringify(value);

async function browser(profile) {
  mkdirSync(profile);
  const child = start(chromium, [
    '--headless', '--disable-background-networking', '--disable-sync', '--no-first-run', '--no-default-browser-check',
    '--disable-component-update', '--disable-default-apps', '--proxy-server=http://127.0.0.1:1',
    '--remote-debugging-port=0', '--user-data-dir=' + profile, 'about:blank',
  ], 'chrome-' + profile.split(/[\\/]/).at(-1));
  const devTools = join(profile, 'DevToolsActivePort');
  const endpoint = await waitFor(async () => {
    const debugPort = readFileSync(devTools, 'utf8').split(/\r?\n/)[0];
    const targets = await (await fetch(`http://127.0.0.1:${debugPort}/json/list`)).json();
    return targets.find(target => target.type === 'page')?.webSocketDebuggerUrl;
  }, 'Chromium endpoint');
  const socket = new WebSocket(endpoint);
  await new Promise((open, error) => { socket.addEventListener('open', open, { once: true }); socket.addEventListener('error', error, { once: true }); });
  let nonce = 0;
  const requests = new Map();
  socket.addEventListener('message', event => {
    const data = JSON.parse(event.data);
    const ticket = requests.get(data.id);
    if (!ticket) return;
    requests.delete(data.id);
    clearTimeout(ticket.timer);
    if (data.error) ticket.reject(new Error(data.error.message));
    else ticket.done(data.result);
  });
  const send = (method, params = {}) => new Promise((done, reject) => {
    const id = ++nonce;
    const timer = setTimeout(() => { requests.delete(id); reject(new Error('Chromium timeout ' + method)); }, 155000);
    requests.set(id, { done, reject, timer });
    socket.send(JSON.stringify({ id, method, params }));
  });
  const evaluate = async expression => {
    const value = await send('Runtime.evaluate', { expression, returnByValue: true, awaitPromise: true });
    if (value.exceptionDetails) throw new Error('Browser eval failed');
    return value.result.value;
  };
  const go = async (url, ready) => {
    await send('Page.navigate', { url });
    await waitFor(() => evaluate(`document.readyState === 'complete' && (${ready})`), 'navigation', 85000);
  };
  const form = async values => {
    const selector = `form:has(input[name="${Object.keys(values)[0]}"])`;
    const ok = await evaluate(`(() => {
      const f=document.querySelector(${serial(selector)}); if(!f) return false;
      for(const [k,v] of Object.entries(${serial(values)})) f.elements.namedItem(k).value=v;
      f.requestSubmit(); return true;
    })()`);
    assert.equal(ok, true, 'expected form missing');
    await pause(300);
  };
  return { evaluate, go, form, cookieNames: async () => (await send('Network.getCookies')).cookies.map(c => c.name), close() { socket.close(); child.kill(); } };
}

console.log(`Testing Windows/Nginx standalone + Laravel installer race resistance on ${sha} (NO Nginx 204 favicon override)`);
const data = join(run, 'mysql');
mkdirSync(data);
const mysqlPort = await port();
const pid = join(run, 'mysql.pid');
const client = ['--no-defaults', '--protocol=TCP', '-h127.0.0.1', '-P' + mysqlPort, '-uroot', '--connect-timeout=2', '--batch', '--skip-column-names'];
const query = sql => checked(join(mysqlBin, 'mysql.exe'), client, { input: sql });
const archive = join(run, 'candidate.tar');
checked('git', ['-C', repo, 'archive', '--format=tar', '-o', archive, sha]);

const scenarios = [
  ...Array.from({ length: repeats }, (_, i) => ({ mode: 'native', label: `native_run_${i + 1}` })),
  { mode: 'laravel', label: 'laravel_run_1' },
];
let dbReady = false;
const results = [];

try {
  checked(join(mysqlBin, 'mysqld.exe'), ['--no-defaults', '--initialize-insecure', '--datadir=' + data, '--console']);
  start(join(mysqlBin, 'mysqld.exe'), ['--no-defaults', '--bind-address=127.0.0.1', '--port=' + mysqlPort, '--datadir=' + data, '--pid-file=' + pid, '--mysqlx=OFF', '--skip-log-bin', '--console'], 'mysqld');
  await waitFor(() => {
    const got = query('SELECT @@datadir, @@pid_file;').split('\t');
    return got[0] && got[1] && resolve(got[0]) === resolve(data) && resolve(got[1]) === resolve(pid);
  }, 'MySQL ownership');
  dbReady = true;

  for (const sc of scenarios) {
    const { mode, label } = sc;
    let tab;
    const app = join(run, label);
    checked(join(phpDir, 'php.exe'), ['-r', 'require $argv[1]; phase21PrivateDirectory($argv[2]);', join(repo, 'engineering/phase-01/tests/installer-acl-fixture.php'), app]);
    checked('tar.exe', ['-xf', archive, '-C', app]);
    cpSync(vendorDir, join(app, 'vendor'), { recursive: true });
    for (const d of ['storage/framework/sessions', 'storage/framework/cache/data', 'storage/framework/views', 'storage/logs', 'storage/app/private', 'storage/app/public', 'bootstrap/cache']) {
      mkdirSync(join(app, d), { recursive: true });
    }
    const internal = join(run, label + '-harness.php');
    if (mode === 'laravel') {
      const phpApp = pSlash(app);
      writeFileSync(internal, `<?php define('LARAVEL_START', microtime(true)); require '${phpApp}/vendor/autoload.php'; $app=require '${phpApp}/bootstrap/app.php'; $app->handleRequest(Illuminate\\Http\\Request::capture());`);
    }
    const dbAccount = label;
    const dbPass = secret();
    const badPass = secret();
    const adminPass = secret();
    const invalidCode = secret();
    query(`CREATE DATABASE ${dbAccount}; CREATE USER '${dbAccount}'@'localhost' IDENTIFIED BY '${dbPass}'; GRANT ALL ON ${dbAccount}.* TO '${dbAccount}'@'localhost';`);

    const web = await port();
    const phpPort = await port();
    const testUrl = `http://127.0.0.1:${web}`;
    const log = name => pSlash(join(run, label + '-' + name + '.log'));
    const phpTarget = mode === 'native' ? '$document_root/index.php' : '"' + pSlash(internal) + '"';
    const nginxCfg = pSlash(join(run, label + '.conf'));

    // Standard production-like Nginx rules WITHOUT any special /favicon.ico HTTP 204 diagnostic override.
    writeFileSync(nginxCfg, `
worker_processes 1;
pid "${pSlash(join(run, label + '.pid'))}";
error_log "${log('nginx-error')}" warn;
events { worker_connections 128; }
http {
  include "${pSlash(join(nginxDir, 'conf/mime.types'))}";
  access_log "${log('nginx-access')}" combined;
  client_body_temp_path "${pSlash(join(nginxDir, 'temp', 'client_body_temp'))}";
  server {
    listen 127.0.0.1:${web};
    server_name localhost;
    root "${pSlash(app)}/public";
    index index.php;
    location ~ /\\. { deny all; }
    location = /install.php { ${fastcgi('$document_root/install.php', phpPort)} }
    location = /index.php { ${fastcgi(phpTarget, phpPort)} }
    location ~ \\.php$ { return 404; }
    location / { try_files $uri $uri/ /index.php?$query_string; }
  }
}
`);
    const env = { ...safeEnv, APP_URL: testUrl, APP_DEBUG: 'false', SESSION_DRIVER: 'file', LOG_CHANNEL: 'single', PHP_FCGI_MAX_REQUESTS: '500', UPI_INSTALLER_SESSION_DIAGNOSTICS: '1' };
    if (mode === 'laravel') env.APP_KEY = 'base64:' + randomBytes(32).toString('base64');
    start(join(phpDir, 'php-cgi.exe'), ['-b', listen + ':' + phpPort, '-d', 'display_errors=0', '-d', 'max_execution_time=160', '-d', 'log_errors=1', '-d', 'error_log=' + log('php'), '-d', 'allow_url_fopen=0', '-d', 'disable_functions=' + disabled], label + '-cgi', env);
    checked(join(nginxDir, 'nginx.exe'), ['-p', pSlash(nginxDir) + '/', '-c', nginxCfg, '-t']);
    start(join(nginxDir, 'nginx.exe'), ['-p', pSlash(nginxDir) + '/', '-c', nginxCfg, '-g', 'daemon off;'], label + '-nginx');

    await waitFor(async () => (await fetch(testUrl + '/deployment-check.json')).ok, label + ' static HTTP');

    // 1. Direct /favicon.ico MUST return static 200 without redirect or Set-Cookie!
    const fav = await fetch(testUrl + '/favicon.ico', { redirect: 'manual' });
    assert.equal(fav.status, 200, `${label}: direct /favicon.ico must return 200`);
    assert.equal(fav.headers.get('set-cookie'), null, `${label}: /favicon.ico must never set session cookies`);

    // 2. Unauthorized mutation and stale-session POSTs must fail closed (403/419).
    const unauthUrl = mode === 'native' ? testUrl + '/install.php?step=database' : testUrl + '/install/migrate';
    const unauthRes = await fetch(unauthUrl, { method: 'POST', redirect: 'manual', body: 'db_host=127.0.0.1' });
    assert.ok([403, 419].includes(unauthRes.status), `${label}: unauthorized setup mutation returned ${unauthRes.status}`);
    if (mode === 'laravel') {
      const getDb = await fetch(testUrl + '/install/database', { redirect: 'manual' });
      const htmlDb = await getDb.text();
      const csrfMatch = htmlDb.match(/name="_token"\s+value="([^"]+)"/);
      const cookieHdr = getDb.headers.getSetCookie().map(c => c.split(';')[0]).join('; ');
      if (csrfMatch && cookieHdr) {
        const csrfOnlyPost = await fetch(unauthUrl, {
          method: 'POST', redirect: 'manual',
          headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: cookieHdr },
          body: `_token=${encodeURIComponent(csrfMatch[1])}`,
        });
        assert.equal(csrfOnlyPost.status, 403, `${label}: valid CSRF without operator auth must return 403`);
      }
    }

    const stepUrl = mode === 'native' ? '/install.php?step=' : '/install/';
    const first = testUrl + stepUrl + 'database';
    const authBox = '!!document.querySelector("[name=setup_token]")';
    const dbBox = '!!document.querySelector("[name=db_password]")';
    const adminBox = '!!document.querySelector("[name=password_confirmation]")';
    const codeFile = join(app, 'storage/installer-setup-token');
    const protectedValues = [dbPass, badPass, adminPass, invalidCode];

    tab = await browser(join(run, label + '-profile'));
    await tab.go(first, authBox);
    if (mode === 'native') {
      const hasInlineIcon = await tab.evaluate('!!document.querySelector("link[rel=icon][href^=\\"data:image/svg+xml\\"]")');
      assert.equal(hasInlineIcon, true, `${label}: missing inline SVG icon in install.php`);
    }

    const record = readFileSync(codeFile, 'utf8').split(':');
    protectedValues.push(record[0]);

    // Invalid + expired proofs fail safely
    await tab.form({ setup_token: invalidCode });
    await waitFor(() => tab.evaluate('/invalid or expired/i.test(document.body.innerText)'), label + ' invalid proof');
    writeFileSync(codeFile, record[0] + ':' + (Math.floor(Date.now() / 1000) - 5) + ':2');
    await tab.form({ setup_token: record[0] });
    await waitFor(() => tab.evaluate('/invalid or expired/i.test(document.body.innerText)'), label + ' expired proof');

    // Authorized submit WITH simultaneous & delayed overlapping /favicon.ico fetches
    await tab.go(first, authBox);
    const current = readFileSync(codeFile, 'utf8').split(':')[0];
    protectedValues.push(current);

    const stormPromise = Promise.all([
      fetch(testUrl + '/favicon.ico', { redirect: 'manual' }),
      pause(10).then(() => fetch(testUrl + '/favicon.ico?delayed=1', { redirect: 'manual' })),
      pause(25).then(() => fetch(testUrl + '/favicon.ico?delayed=2', { redirect: 'manual' })),
    ]);
    await tab.form({ setup_token: current });
    const storm = await stormPromise;
    assert.equal(storm[0].status, 200);
    assert.equal(storm[1].status, 200);
    assert.equal(storm[2].status, 200);
    assert.equal(storm[0].headers.get('set-cookie'), null);

    await waitFor(() => tab.evaluate(dbBox), label + ' database form');

    // Stale unauthenticated POST cannot steal or disrupt session; bad DB fails cleanly
    const staleCsrf = await fetch(testUrl + stepUrl + 'database', {
      method: 'POST', redirect: 'manual',
      headers: { 'Content-Type': 'application/x-www-form-urlencoded', Cookie: 'UPI_NATIVE_STALE=forged' },
      body: '_token=invalid&db_host=127.0.0.1',
    });
    assert.ok([403, 419].includes(staleCsrf.status), `${label}: stale CSRF returned ${staleCsrf.status}`);

    const inputs = { db_password: badPass, db_host: '127.0.0.1', db_port: String(mysqlPort), db_database: dbAccount, db_username: dbAccount, app_url: testUrl, app_name: 'Consolidated Test' };
    await tab.form(inputs);
    await waitFor(() => tab.evaluate('/connect to the database/i.test(document.body.innerText)'), label + ' DB validation fail');

    // Delayed favicon storm overlapping real DB save
    const dbStorm = Promise.all([
      fetch(testUrl + '/favicon.ico?over=1', { redirect: 'manual' }),
      pause(20).then(() => fetch(testUrl + '/favicon.ico?over=2', { redirect: 'manual' })),
    ]);
    await tab.form({ ...inputs, db_password: dbPass });
    const dbStormRes = await dbStorm;
    assert.equal(dbStormRes[0].status, 200);
    assert.equal(dbStormRes[1].status, 200);

    await waitFor(() => tab.evaluate(mode === 'laravel'
      ? 'location.pathname.endsWith("/install/database") && !!document.querySelector("[name=setup_token]") && document.readyState === "complete"'
      : 'location.href.includes("migrate") && document.readyState === "complete"'), label + ' saved database');
    assert.ok(existsSync(join(app, '.env')));

    tab.close();
    tab = await browser(join(run, label + '-resume'));
    await tab.go(first, authBox);
    const recovery = readFileSync(codeFile, 'utf8').split(':')[0];
    protectedValues.push(recovery);
    assert.notEqual(recovery, current);
    await tab.form({ setup_token: recovery });
    await waitFor(() => tab.evaluate('location.href.includes("migrate") && document.readyState === "complete"'), label + ' recovery');

    if (mode === 'laravel') {
      await tab.evaluate('document.querySelector("#run-btn").click(); true');
      await waitFor(() => tab.evaluate('!document.querySelector("#next-btn").classList.contains("hidden")'), 'Laravel migrations', 90000);
      await tab.evaluate('document.querySelector("#next-btn").click(); true');
    } else {
      await tab.evaluate('document.querySelector("form[action$=migrate]").requestSubmit(); true');
    }
    await waitFor(() => tab.evaluate(adminBox), label + ' admin form', 90000);
    await tab.form({ name: 'Consolidated Operator', email: label + '@example.test', password: adminPass, password_confirmation: adminPass });
    await waitFor(() => existsSync(join(app, 'storage/installed')), label + ' installed marker');
    await waitFor(() => tab.evaluate('location.href.includes("done") && document.readyState === "complete"'), label + ' done view');

    assert.equal(query(`SELECT COUNT(*) FROM ${dbAccount}.users WHERE role='admin';`), '1');
    assert.equal(query(`SELECT COUNT(*) FROM ${dbAccount}.migrations;`), '28');
    assert.equal(existsSync(codeFile), false);
    await tab.go(first, '!document.querySelector("[name=setup_token]") && !document.querySelector("[name=db_password]")');

    // Scan logs & sessions for zero canary leaks
    const walk = p => readdirSync(p, { withFileTypes: true }).flatMap(e => e.isDirectory() ? walk(join(p, e.name)) : [join(p, e.name)]);
    const files = ['nginx-access', 'nginx-error', 'php', 'cgi'].map(n => join(run, label + '-' + n + '.log')).filter(existsSync)
      .concat(walk(join(app, 'storage/logs')), walk(join(app, 'storage/framework/sessions')));
    for (const f of files) {
      const body = readFileSync(f, 'utf8');
      assert.ok(protectedValues.every(v => !body.includes(v)), `canary leaked in ${f}`);
    }
    // Locked install.php still serves inline icon + 403 cleanly
    const lockedRes = await fetch(testUrl + '/install.php', { redirect: 'manual' });
    assert.equal(lockedRes.status, 403);
    assert.ok((await lockedRes.text()).includes('data:image/svg+xml'));

    results.push({ label, mode, status: 'PASS', migrations: 28, canary_files_scanned: files.length });
    console.log(`PASS ${label} (${mode}) completed cleanly without diagnostic HTTP 204 rule`);
    tab.close();
    tab = null;
    try { rmSync(join(app, 'vendor'), { recursive: true, force: true }); } catch {}
  }
  writeFileSync(join(outDir, 'windows-race-results.json'), JSON.stringify({ candidate_sha: sha, results }, null, 2) + '\n');
} finally {
  if (dbReady) {
    try { query('SHUTDOWN;'); } catch {}
  }
  for (const child of children.reverse()) {
    if (child.exitCode === null) child.kill();
  }
  await pause(800);
  try {
    rmSync(data, { recursive: true, force: true, maxRetries: 10, retryDelay: 400 });
  } catch (cleanupErr) {
    console.warn('Warning cleaning temporary mysql:', cleanupErr.message);
  }
}
