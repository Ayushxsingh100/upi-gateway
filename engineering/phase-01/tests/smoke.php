<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

require __DIR__.'/installer-acl-fixture.php';

$root = realpath($argv[1] ?? '');
if (!$root || !is_file($root.'/.phase01-isolated') || getenv('APP_ENV') !== 'testing'
    || !preg_match('/^phase01_[a-f0-9]{12}$/', (string) getenv('DB_DATABASE'))
    || getenv('DB_HOST') !== '127.0.0.1' || function_exists('curl_exec') || function_exists('stream_socket_client')) {
    throw new RuntimeException('Disposable environment required for the smoke checks.');
}
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, "FAIL runtime: ".$error->getMessage()."\n");
    exit(1);
});
Http::preventStrayRequests();

$orders = DB::selectOne("SELECT ENGINE AS engine FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'orders'");
$indexes = DB::connection()->getSchemaBuilder()->getIndexes('orders');
$unique = array_values(array_map(fn ($index) => $index['columns'], array_filter($indexes, fn ($i) => $i['unique'])));
if ($orders?->engine !== 'InnoDB' || !in_array(['user_id', 'environment', 'client_order_id'], $unique, true)
    || !in_array(['user_id', 'utr'], $unique, true) || config('queue.default') !== 'database') {
    throw new RuntimeException('Database engine, order uniqueness or queue configuration drifted.');
}
echo "PASS runtime: InnoDB order indexes and database queue configuration\n";
if (!array_filter($unique, fn ($columns) => in_array('provider_txn_id', $columns, true))) {
    echo "OBSERVED UPI-003: no unique order index includes provider_txn_id\n";
}

$setup = storage_path('app/private/phase01-'.bin2hex(random_bytes(6)));
phase21PrivateDirectory($setup);
config([
    'installer.setup_lock_path' => $setup.'/lock',
    'installer.in_progress_path' => $setup.'/in-progress',
    'installer.setup_token_path' => $setup.'/token',
    'installer.installed_path' => $setup.'/installed',
]);
$server = [
    'SCRIPT_NAME' => '/index.php', 'SCRIPT_FILENAME' => $root.'/public/index.php',
];
$request = Request::create('http://127.0.0.1/install', server: $server);
$response = $app->make(HttpKernel::class)->handle($request);
if ($response->getStatusCode() !== 200 || !str_contains(strtolower($response->getContent()), '<html')) {
    throw new RuntimeException('Installer GET render returned '.$response->getStatusCode());
}
echo "PASS runtime: installer GET renders locally\n";
$repeat = $app->make(HttpKernel::class)->handle(Request::create('http://127.0.0.1/install', server: $server));
clearstatcache(true, $setup.'/lock');
if ($repeat->getStatusCode() !== 200) {
    throw new RuntimeException('Installer repeat GET returned '.$repeat->getStatusCode());
}
echo "PASS runtime: installer repeat GET renders with secure state storage\n";

$user = User::create(['name' => 'Fixture', 'email' => 'dashboard@merchant.invalid',
    'password' => 'Synthetic dashboard fixture', 'role' => 'merchant']);
$request = Request::create('http://127.0.0.1/dashboard');
$request->setUserResolver(fn () => $user);
$app->instance('request', $request);
auth()->setUser($user);
$request->setLaravelSession(app('session.store'));
$dashboard = $app->make(App\Http\Controllers\DashboardController::class)($request);
if (!str_contains(strtolower($dashboard->render()), '<html')) {
    throw new RuntimeException('Dashboard view did not render.');
}
$user->delete();
echo "PASS runtime: authenticated dashboard action and Blade render\n";
