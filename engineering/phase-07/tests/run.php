<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

$root = realpath($argv[1] ?? '');
if (! $root || ! is_file($root.'/.phase07-isolated') || is_link($root.'/.phase07-isolated')
    || is_link($root)
    || file_exists($root.'/.env') || file_exists($root.'/.env.local') || file_exists($root.'/.env.production')
    || file_exists($root.'/bootstrap/cache/config.php') || file_exists($root.'/bootstrap/cache/routes-v7.php')
    || getenv('APP_ENV') !== 'testing' || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
    || function_exists('curl_exec') || function_exists('stream_socket_client')) {
    fwrite(STDERR, "Refusing to run outside the isolated Phase 7 candidate workspace with outbound PHP transports disabled and no ambient .env or config cache.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'FAIL test harness: '.$error->getMessage()."\n");
    exit(1);
});
Http::preventStrayRequests();
Carbon::setTestNow(Carbon::parse('2026-01-02T03:04:05Z'));

function same(mixed $expected, mixed $actual, string $description = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description ?: 'Unexpected result: expected '.var_export($expected, true).', got '.var_export($actual, true));
    }
}

function raises(string $type, callable $action): Throwable
{
    try {
        $action();
    } catch (Throwable $exception) {
        if ($exception instanceof $type) {
            return $exception;
        }
        throw $exception;
    }
    throw new RuntimeException("Expected {$type}");
}

$dbName = (string) config('database.connections.mysql.database');
if (! preg_match('/^phase(?:01|07)_[a-f0-9]{12}$/', $dbName)
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'db'], true)
    || config('database.connections.mysql.url') || config('database.connections.mysql.unix_socket')) {
    throw new RuntimeException('Disposable MySQL/MariaDB guard refused the configured target.');
}

// Load shared helpers (fakeHttp, merchant, account, inTransaction, setFixtureLease, sandboxEvent) without altering Phase 1/1.1 files.
$phase7Only = in_array('--phase7-only', $argv, true);
$groups = $phase7Only
    ? [
        __DIR__.'/../../phase-01/tests/providers.php',
        __DIR__.'/../../phase-01.1/tests/providers.php',
        __DIR__.'/../../phase-01/tests/database.php',
        __DIR__.'/../../phase-01.1/tests/database.php',
        __DIR__.'/reconciliation-and-financial.php',
    ]
    : [
        __DIR__.'/../../phase-01/tests/providers.php',
        __DIR__.'/../../phase-01.1/tests/providers.php',
        __DIR__.'/../../phase-01/tests/database.php',
        __DIR__.'/../../phase-01.1/tests/database.php',
        ...glob(__DIR__.'/../../phase-01.1/tests/protected-*.php'),
        __DIR__.'/reconciliation-and-financial.php',
    ];
// Notice when --phase7-only is passed, only FIN-* cases are executed while loading phase-01 helper functions above.
if ($phase7Only) {
    $helperFiles = array_slice($groups, 0, -1);
    foreach ($helperFiles as $helperFile) {
        require_once $helperFile;
    }
    $groups = [end($groups)];
}

$failed = 0;
$passed = 0;
foreach ($groups as $group) {
    foreach (require $group as $id => $case) {
        try {
            $case();
            $passed++;
            echo "PASS {$id}\n";
        } catch (Throwable $exception) {
            $failed++;
            fwrite(STDERR, "FAIL {$id} ".$exception::class.': '.$exception->getMessage()."\n");
        }
    }
}
echo "SUMMARY passed={$passed} failed={$failed}\n";
exit((int) ($failed > 0));
