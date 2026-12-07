<?php

declare(strict_types=1);

use App\Http\Controllers\InstallController;
use App\Http\Controllers\PaymentAccountController;
use App\Http\Middleware\RedirectIfInstalled;
use App\Models\User;
use App\Support\InstallationManager;
use Dotenv\Dotenv;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Session\FileSessionHandler;
use Illuminate\Session\Store;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\ViewErrorBag;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;

require __DIR__.'/installer-acl-fixture.php';
$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root.'/.phase01-isolated') || getenv('APP_ENV') !== 'testing'
    || !preg_match('/^phase01_[a-f0-9]{12}$/', (string) getenv('DB_DATABASE'))
    || getenv('DB_HOST') !== '127.0.0.1' || function_exists('curl_exec') || function_exists('stream_socket_client')) {
    throw new RuntimeException('A disposable runtime is required.');
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $e): never {
    fwrite(STDERR, 'FAIL installer: '.$e::class.' '.$e->getMessage()."\n");
    exit(1);
});
Http::preventStrayRequests();

function check21(bool $ok, string $label): void
{
    if (!$ok) {
        throw new RuntimeException($label);
    }
}

function setup21(): string
{
    $path = storage_path('app/private/phase21-'.bin2hex(random_bytes(8)));
    phase21PrivateDirectory($path);
    config([
        'installer.setup_lock_path' => $path.'/lock',
        'installer.in_progress_path' => $path.'/progress',
        'installer.setup_token_path' => $path.'/code',
        'installer.installed_path' => $path.'/installed',
        'installer.env_path' => $path.'/.env',
    ]);

    return $path;
}

function code21(string $dir): string
{
    return explode(':', file_get_contents($dir.'/code'))[0];
}

function request21(array $input = [], string $path = '/install/database', ?Store $session = null): Request
{
    $request = Request::create($path, 'POST', $input, server: [
        'HTTP_REFERER' => 'http://localhost/install/database', 'REMOTE_ADDR' => '127.0.0.1',
    ]);
    $session ??= app('session.store');
    if (!$session->isStarted()) {
        $session->start();
    }
    $request->setLaravelSession($session);
    app()->instance('request', $request);
    app('view')->share('errors', new ViewErrorBag);

    return $request;
}

$installer = app(InstallationManager::class);
$controller = app(InstallController::class);
$dir = setup21();
session_save_path($dir);
$installer->ensureSetupState();
$operatorCode = code21($dir);
$request = request21();
$request->session()->put('installer.setup_authorized', true);
$_SESSION['_installer_setup_authorized'] = true;
check21(!$installer->isRequestAuthorized($request) && !$installer->isRequestAuthorized(), 'Legacy setup flags conferred authority');
$body = $controller->database($request)->render();
check21(str_contains($body, 'name="setup_token"') && !str_contains($body, $operatorCode), 'Installer rendered private proof');
foreach (['databaseSave', 'migrateRun', 'adminSave'] as $action) {
    try {
        $controller->{$action}($request);
        check21(false, 'An installer mutation accepted an unauthorized request');
    } catch (HttpExceptionInterface $e) {
        check21($e->getStatusCode() === 403, 'Unauthorized setup did not fail closed');
    }
}
check21(!is_file($dir.'/.env'), 'An unauthorized action persisted configuration');
echo "PASS 21-01 unauthorized setup is denied and proof stays local\n";

$bad = request21(['setup_token' => str_repeat('1', 64)]);
$controller->authorizeSetup($bad);
check21(!$installer->isRequestAuthorized($bad), 'Wrong operator code was accepted');
$queryOnly = request21([], '/install/authorize?setup_token='.$operatorCode);
$controller->authorizeSetup($queryOnly);
check21(!$installer->isRequestAuthorized($queryOnly), 'Operator code was read from the query string');
$authorized = request21(['setup_token' => $operatorCode]);
$beforeId = $authorized->session()->getId();
$controller->authorizeSetup($authorized);
check21($installer->isRequestAuthorized($authorized), 'Valid operator code did not authorize the session');
check21($authorized->session()->getId() !== $beforeId, 'Authorization did not regenerate session ID');
check21(!$installer->authorizeOperator($operatorCode), 'Redeemed operator code remained valid');
$grant = $authorized->session()->get(InstallationManager::OPERATOR_GRANT);
check21(is_string($grant) && $grant !== $operatorCode && $grant !== code21($dir), 'Session contains a raw operator code');
$_SESSION[InstallationManager::OPERATOR_GRANT] = $grant;
check21($installer->isRequestAuthorized(), 'Native session did not recognize a current operator grant');
echo "PASS 21-02 valid body-only proof authorizes and rotates, replay and query input are denied\n";

$newCode = code21($dir);
file_put_contents($dir.'/code', $newCode.':'.(time() - 5).':2');
check21(!$installer->isRequestAuthorized($authorized) && !$installer->authorizeOperator($newCode), 'Expired authorization was accepted');
$legacyCode = str_repeat('a', 64);
file_put_contents($dir.'/code', $legacyCode.':'.(time() + 1800));
check21(!$installer->authorizeOperator($legacyCode), 'Previously exposed record format was accepted');
$installer->ensureSetupState();
check21(code21($dir) !== $legacyCode && $installer->authorizeOperator(code21($dir)) !== null, 'Legacy code could not be replaced through normal setup');
echo "PASS 21-03 expired and previous-format proof are rejected and setup can recover\n";

if (function_exists('proc_open')) {
    $workerCode = '[$path, $expected] = array_slice($argv, 1); $file=fopen($path, "r+"); exit((int)((flock($file, LOCK_EX | LOCK_NB) ? "yes" : "no") !== $expected));';
    $otherWorker = static function (string $expected) use ($workerCode, $dir): void {
        $process = proc_open(
            [PHP_BINARY, '-n', '-r', $workerCode, $dir.'/lock', $expected],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            null,
            ['bypass_shell' => true]
        );
        if (!is_resource($process)) {
            throw new RuntimeException('Lock test worker could not start.');
        }
        foreach ($pipes as $pipe) {
            fclose($pipe);
        }
        check21(proc_close($process) === 0, 'Independent worker acquired the lock at the wrong time');
    };
    $installer->withSetupLock(fn () => $otherWorker('no'));
    $otherWorker('yes');
    echo "PASS 21-04 setup lock serializes independent processes\n";
} else {
    echo "SKIP 21-04 independent process execution is unavailable\n";
}

$private = $dir.'/lock';
$installer->ensureSetupState();
check21($installer->privateFileIsValid($private), 'A safe setup lock could not be checked again');
if (PHP_OS_FAMILY === 'Windows') {
    $broad = $dir.'/acl-negative';
    phase21PrivateDirectory($broad, true);
    $original = config('installer');
    config([
        'installer.setup_lock_path' => $broad.'/lock',
        'installer.setup_token_path' => $broad.'/code',
        'installer.in_progress_path' => $broad.'/progress',
        'installer.installed_path' => $broad.'/installed',
        'installer.env_path' => $broad.'/.env',
    ]);
    $rejected = false;
    try {
        $installer->ensureSetupState();
    } catch (RuntimeException) {
        $rejected = true;
    } finally {
        config(['installer' => $original]);
    }
    check21($rejected && !file_exists($broad.'/code'), 'A broad Windows ACL allowed code creation');
} else {
    chmod($private, 0644);
    check21(!$installer->privateFileIsValid($private), 'An unsafe POSIX mode was accepted');
    chmod($private, 0600);
}
echo "PASS 21-05 repeat private lock access and unsafe permissions\n";

$request = request21(['setup_token' => code21($dir)]);
$controller->authorizeSetup($request);
$active = $request->session()->get(InstallationManager::OPERATOR_GRANT);
$secrets = ['db_password', 'setup_token', 'merchant_key', 'client_secret', 'password', 'password_confirmation'];
$values = array_combine($secrets, array_map(fn ($key) => 'synthetic-sensitive-'.$key, $secrets));
$flashing = request21($values + ['label' => 'Safe retry label']);
$flashing->headers->remove('Accept');
app(ExceptionHandler::class)->render($flashing, ValidationException::withMessages(['label' => 'Validation failed']));
$input = $flashing->session()->getOldInput();
foreach ($secrets as $key) {
    check21(!array_key_exists($key, $input), 'A sensitive field was flashed on validation');
}
check21(($input['label'] ?? null) === 'Safe retry label', 'Non-secret input was not preserved');
$flashing->session()->put(InstallationManager::OPERATOR_GRANT, $active);
$flashing->session()->put('_old_input', ['db_password' => 'legacy-synthetic-db-value']);
$view = view('install.database', ['setupAuthorized' => true])->render();
check21(!str_contains($view, 'legacy-synthetic-db-value'), 'Old DB password is rendered');
echo "PASS 21-06 validation flashes and database form omit secrets\n";

$owner = User::create([
    'name' => 'Installer regression merchant', 'email' => 'installer-test@merchant.invalid',
    'password' => 'Synthetic Login Fixture!',
]);
check21(Auth::attempt(['email' => $owner->email, 'password' => 'Synthetic Login Fixture!']), 'Existing merchant login failed');
foreach ([
    ['provider' => 'paytm_pg', 'mid' => 'FIXTUREMID', 'merchant_key' => 'synthetic-paytm-key'],
    ['provider' => 'phonepe_pg', 'client_id' => 'fixture-client', 'client_version' => '1', 'client_secret' => 'synthetic-phonepe-key'],
] as $input) {
    $payment = request21($input + ['label' => 'Fixture account', 'payee_name' => 'Fixture', 'environment' => 'production'], '/accounts');
    $payment->setUserResolver(fn () => $owner);
    app(PaymentAccountController::class)->store($payment);
    $account = $owner->paymentAccounts()->where('provider', $input['provider'])->sole();
    $secret = $input['provider'] === 'paytm_pg' ? 'merchant_key' : 'client_secret';
    check21($account->credential($secret) === $input[$secret], 'Valid provider credential did not persist');
    check21(!str_contains($account->getRawOriginal('credentials'), $input[$secret]), 'Provider credential was stored in plaintext');
}
echo "PASS 21-07 merchant authentication and provider credential encryption unchanged\n";

$connection = config('database.connections.mysql');
$installer->withAuthorizedSetup($flashing, fn () => $installer->writeEnvironment([
    'db_connection' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => $connection['port'],
    'db_database' => $connection['database'], 'db_username' => $connection['username'],
    'db_password' => $connection['password'], 'app_url' => 'http://localhost', 'app_name' => 'Synthetic Setup',
]));
check21($installer->privateFileIsValid($dir.'/.env'), 'Environment was not saved privately');
check21($installer->verifySavedDatabaseConfiguration(), 'Interrupted setup could not recover the saved database');
$flashing->session()->forget(InstallationManager::OPERATOR_GRANT);
check21(!$installer->isRequestAuthorized($flashing), 'Saved database conferred operator authority');
$resumed = request21(['setup_token' => code21($dir)]);
check21($controller->authorizeSetup($resumed)->getTargetUrl() === route('install.migrate'), 'Authorized operator could not resume');
echo "PASS 21-09 private environment persists and only fresh proof resumes setup\n";

$installer->withAuthorizedSetup($resumed, fn () => $installer->markInstalled());
check21($installer->isInstalled() && !$installer->isRequestAuthorized($resumed), 'Finalization did not close setup access');
check21(!file_exists($dir.'/code'), 'Finalization retained the operator code');
echo "PASS 21-08 completed installation revokes operator authorization\n";

$dir = setup21();
$installer->ensureSetupState();
for ($attempt = 0; $attempt < 5; $attempt++) {
    check21($installer->authorizeOperator('invalid', '192.0.2.10') === null, 'Invalid proof accepted');
}
$current = code21($dir);
try {
    $installer->authorizeOperator($current, '192.0.2.10');
    check21(false, 'A rate-limited redemption was accepted');
} catch (HttpExceptionInterface $e) {
    $retry = (int) ($e->getHeaders()['Retry-After'] ?? 0);
    check21($e->getStatusCode() === 429 && $retry > 0 && $retry <= 60, 'Invalid throttle response');
}
check21(code21($dir) === $current, 'Rate limiting changed current proof');
check21(is_string($installer->authorizeOperator($current, '192.0.2.11')), 'A separate peer could not authorize');
echo "PASS 21-10 failed setup attempts are bounded without consuming proof\n";

$path = public_path('phase21-state-'.bin2hex(random_bytes(6)));
phase21PrivateDirectory($path);
config(['installer.setup_lock_path' => $path.'/lock']);
try {
    $installer->withSetupLock(fn () => check21(false, 'Public directory accepted as setup storage'));
    check21(false, 'Public setup storage was not rejected');
} catch (RuntimeException $e) {
    check21($e->getMessage() === 'Installer file directory is unsafe.', 'Unexpected storage failure');
}
check21(! file_exists($path.'/lock'), 'State was written inside the public tree');
rmdir($path);
echo "PASS 21-11 web-served directories are rejected for private setup state\n";

$dir = setup21();
$installer->ensureSetupState();
$cookieName = config('session.cookie');
$files = new FileSessionHandler(new Filesystem, $dir, 120);
$save = request21([
    'db_connection' => 'mysql', 'db_host' => '127.0.0.1', 'db_port' => $connection['port'],
    'db_database' => $connection['database'], 'db_username' => $connection['username'],
    'db_password' => $connection['password'], 'app_url' => 'https://gateway.example.test/review',
    'app_name' => 'Installer handoff fixture',
]);
$save->setLaravelSession(new Store($cookieName, $files));
$save->session()->start();
$controller->authorizeSetup(request21(['setup_token' => code21($dir)], session: $save->session()));
$oldId = $save->session()->getId();
$save->session()->save();
$response = $controller->databaseSave($save);
$save->session()->save();
$settings = Dotenv::parse(file_get_contents($dir.'/.env'));
check21($settings['SESSION_COOKIE'] !== $cookieName && $settings['SESSION_PATH'] === '/review/'
    && $settings['SESSION_SECURE_COOKIE'] === 'true', 'The fixture did not change cookie identity and scope');
check21($response->getTargetUrl() === route('install.database'), 'Database save did not redirect to authorization');
check21($oldId !== $save->session()->getId() && $files->read($oldId) === ''
    && !$installer->isRequestAuthorized($save), 'The save request retained its original authorization');
check21($settings['DB_DATABASE'] === $connection['database'] && $settings['DB_PASSWORD'] === $connection['password']
    && $installer->verifySavedDatabaseConfiguration(), 'Database save did not retain usable configuration');
echo "PASS 21-12 database save changes cookie identity and returns to authorization with private settings intact\n";

$next = request21();
$next->setLaravelSession(new Store($settings['SESSION_COOKIE'], $files));
$next->session()->start();
$page = $controller->database($next)->render();
check21(str_contains($page, 'name="setup_token"') && str_contains($page, 'continue to migrations')
    && !str_contains($page, 'name="db_password"') && !str_contains($page, code21($dir))
    && !str_contains($page, $connection['password']), 'Recovery page did not safely guide reauthorization');
foreach (['migrate', 'migrateRun'] as $action) {
    try {
        $controller->{$action}($next);
        check21(false, 'Migration accepted a fresh session without proof');
    } catch (HttpExceptionInterface $e) {
        check21($e->getStatusCode() === 403, 'Unauthorized migration did not fail closed');
    }
}
echo "PASS 21-13 a new cookie context sees recovery instructions and cannot open or run migrations\n";

$proof = code21($dir);
$reauthorize = request21(['setup_token' => $proof], session: $next->session());
$nextId = $next->session()->getId();
$response = $controller->authorizeSetup($reauthorize);
check21($response->getTargetUrl() === route('install.migrate')
    && $nextId !== $next->session()->getId() && code21($dir) !== $proof, 'Fresh proof did not continue under a regenerated session');
check21($controller->migrate($next)->name() === 'install.migrate'
    && $controller->migrateRun($next)->getData()->success, 'Authorized operator could not continue to migrations');
check21(Dotenv::parse(file_get_contents($dir.'/.env')) === $settings, 'Reauthorization changed the saved database settings');
echo "PASS 21-14 fresh proof rotates the code and resumes migrations with the saved database\n";

$current = code21($dir);
file_put_contents($dir.'/code', $current.':'.(time() - 5).':2');
try {
    $controller->migrateRun($next);
    check21(false, 'Migration accepted an expired post-save grant');
} catch (HttpExceptionInterface $e) {
    check21($e->getStatusCode() === 403, 'Expired post-save grant did not fail closed');
}
$controller->authorizeSetup(request21(['setup_token' => $current], session: $next->session()));
check21(!$installer->isRequestAuthorized($next), 'Expired code authorized a migration session');
$controller->database($next);
$controller->authorizeSetup(request21(['setup_token' => code21($dir)], session: $next->session()));
$installer->withAuthorizedSetup($next, fn () => $installer->markInstalled());
$response = app(RedirectIfInstalled::class)->handle($next, static function (): never {
    throw new RuntimeException('Completed installation let a setup request through');
});
check21($response->getTargetUrl() === route('home') && !$installer->isRequestAuthorized($next)
    && !is_file($dir.'/code'), 'Completed installation did not close the reauthorized workflow');
echo "PASS 21-15 expired authorization is refused and completed installation locks the resumed workflow\n";
