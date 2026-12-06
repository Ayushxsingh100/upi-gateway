<?php

declare(strict_types=1);

use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root.'/.phase01-isolated') || is_link($root.'/.phase01-isolated')
    || getenv('APP_ENV') !== 'testing' || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
    || function_exists('curl_exec') || function_exists('stream_socket_client')) {
    fwrite(STDERR, "Use the isolated Phase 1 launcher with outbound PHP transports disabled.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, "FAIL test harness: ".$error->getMessage()."\n");
    exit(1);
});
Http::preventStrayRequests();
Carbon::setTestNow(Carbon::parse('2026-01-02T03:04:05Z'));

function same(mixed $expected, mixed $actual, string $description = ''): void
{
    if ($expected !== $actual) {
        throw new RuntimeException($description ?: 'Unexpected result');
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

$groups = [__DIR__.'/providers.php'];
if (in_array('--phase11', $argv, true)) {
    $groups[] = __DIR__.'/../../phase-01.1/tests/providers.php';
}
if (in_array('--mysql', $argv, true)) {
    if (!preg_match('/^phase01_[a-f0-9]{12}$/', (string) config('database.connections.mysql.database'))
        || !in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'db'], true)
        || config('database.connections.mysql.url') || config('database.connections.mysql.unix_socket')) {
        throw new RuntimeException('Disposable MySQL database guard refused the configured target.');
    }
    $groups[] = __DIR__.'/database.php';
    if (in_array('--phase11', $argv, true)) {
        $groups[] = __DIR__.'/../../phase-01.1/tests/database.php';
        array_push($groups, ...glob(__DIR__.'/../../phase-01.1/tests/protected-*.php'));
    }
}

$failed = 0;
foreach ($groups as $group) {
    foreach (require $group as $id => $case) {
        try {
            $case();
            echo "PASS {$id}\n";
        } catch (Throwable $exception) {
            $failed++;
            fwrite(STDERR, "FAIL {$id} ".$exception::class.': '.$exception->getMessage()."\n");
        }
    }
}
exit((int) ($failed > 0));
