<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

function checkFixture(bool $valid, string $message): void
{
    if (! $valid) {
        throw new RuntimeException($message);
    }
}

function blockedFunctions(): array
{
    return ['curl_exec', 'curl_multi_exec', 'fsockopen', 'pfsockopen', 'stream_socket_client', 'socket_create',
        'socket_connect', 'gethostbyname', 'gethostbynamel', 'dns_get_record', 'exec', 'shell_exec', 'system',
        'passthru', 'popen', 'mail'];
}

function bootWorkers(array $arguments): Application
{
    $root = realpath($arguments[1] ?? '');
    checkFixture($root !== false && is_file($root.'/.phase01-isolated') && ! is_link($root.'/.phase01-isolated')
        && ! file_exists($root.'/.env') && getenv('APP_ENV') === 'testing'
        && getenv('PHASE3_DISPOSABLE_DB_CONFIRM') === '1'
        && ! filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL), 'Disposable offline worker guard refused this runtime.');
    foreach (blockedFunctions() as $function) {
        checkFixture(! function_exists($function), 'An outbound transport is available.');
    }

    require $root.'/vendor/autoload.php';
    $app = require $root.'/bootstrap/app.php';
    $app->make(Kernel::class)->bootstrap();
    $db = config('database.connections.mysql');
    checkFixture(config('app.env') === 'testing' && config('database.default') === 'mysql'
        && preg_match('/^phase01_[a-f0-9]{12}$/', $db['database']) === 1
        && $db['host'] === '127.0.0.1' && empty($db['url']) && empty($db['unix_socket']), 'Disposable SQL guard refused this connection.');

    Http::preventStrayRequests();
    Http::fake([]);
    config(['cache.default' => 'database', 'queue.default' => 'database']);

    return $app;
}

function merchantFixture(string $label): User
{
    return User::create(['name' => 'Synthetic fixture', 'email' => $label.'@merchant.invalid', 'password' => 'Fixture only']);
}

function connectionId(): int
{
    return (int) DB::selectOne('SELECT CONNECTION_ID() AS id')->id;
}

function waitForFixture(string $file): void
{
    $deadline = microtime(true) + 40;
    do {
        clearstatcache(true, $file);
        if (is_file($file)) {
            return;
        }
        usleep(20000);
    } while (microtime(true) < $deadline);

    throw new RuntimeException('Fixture barrier timed out: '.basename($file));
}

function marker(string $file, mixed $value): void
{
    file_put_contents($file.'.tmp', json_encode($value, JSON_THROW_ON_ERROR), LOCK_EX);
    checkFixture(rename($file.'.tmp', $file), 'Could not publish fixture marker.');
}

function markerValue(string $file): mixed
{
    waitForFixture($file);

    return json_decode(file_get_contents($file), true, flags: JSON_THROW_ON_ERROR);
}

function workerArguments(array $argv): array
{
    [$directory, $slot] = array_slice($argv, 3, 2);
    $args = array_slice($argv, 5);
    $private = realpath(storage_path('app/private'));
    $real = realpath($directory);
    checkFixture(! function_exists('proc_open') && $real !== false && str_starts_with($real, $private.DIRECTORY_SEPARATOR)
        && preg_match('/^[a-z0-9-]+$/', $slot) === 1, 'Invalid fixture worker arguments.');
    marker("$directory/ready-$slot", [getmypid(), connectionId()]);

    return [$directory, $slot, ...$args];
}

final class SqlWorkers
{
    public readonly string $directory;

    private array $processes = [];

    private array $identities;

    public function __construct(private readonly string $fixture)
    {
        $this->directory = storage_path('app/private/phase3-'.bin2hex(random_bytes(8)));
        checkFixture(function_exists('proc_open') && mkdir($this->directory, 0700), 'Unable to create the isolated worker session.');
        $this->identities = [[getmypid(), connectionId()]];
    }

    public function start(string $slot, string ...$arguments): void
    {
        $command = [PHP_BINARY];
        if (php_ini_loaded_file()) {
            array_push($command, '-c', php_ini_loaded_file());
        }
        array_push($command, '-d', 'allow_url_fopen=0', '-d', 'disable_functions='.implode(',', [...blockedFunctions(), 'proc_open']),
            $this->fixture, base_path(), 'worker', $this->directory, $slot, ...$arguments);
        $process = proc_open($command, [
            0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'],
            1 => ['file', $this->path("out-$slot"), 'w'],
            2 => ['file', $this->path("err-$slot"), 'w'],
        ], $pipes, base_path(), null, ['bypass_shell' => true]);
        checkFixture(is_resource($process), 'Cannot start isolated worker.');
        $this->processes[] = $process;
        $this->identities[] = markerValue($this->path("ready-$slot"));
    }

    public function path(string $file): string
    {
        return $this->directory.'/'.$file;
    }

    public function result(string $slot): mixed
    {
        return markerValue($this->path("result-$slot"));
    }

    public function assertWaiting(string ...$slots): void
    {
        foreach ($slots as $slot) {
            waitForFixture($this->path("attempt-$slot"));
        }
        usleep(300000);
        foreach ($slots as $slot) {
            checkFixture(! is_file($this->path("result-$slot")), 'An operation did not overlap the held SQL row.');
        }
    }

    public function evidence(string $name, string $details): void
    {
        $count = count($this->identities);
        $pids = array_unique(array_column($this->identities, 0));
        $connections = array_unique(array_column($this->identities, 1));
        checkFixture(count($pids) === $count && count($connections) === $count, 'Workers or SQL connections were shared.');
        echo 'PASS '.$name.' PIDs '.implode(',', $pids).' SQL connections '.implode(',', $connections).' '.$details.PHP_EOL;
    }

    public function close(): void
    {
        while (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        foreach ($this->processes as $process) {
            if (proc_get_status($process)['running']) {
                proc_terminate($process);
            }
            proc_close($process);
        }
    }
}
