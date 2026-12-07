<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__.'/workers.php';

bootWorkers($argv);
config(['gateway.order_write_limit_enabled' => true, 'gateway.order_write_limit_attempts' => 1]);

function sandboxRequest(User $merchant, string $path, string $method): array
{
    $request = Request::create('/api/v1/'.$path, $method, server: [
        'HTTP_ACCEPT' => 'application/json',
        'HTTP_X_API_KEY' => $merchant->sandbox_api_key,
        'HTTP_X_API_SECRET' => $merchant->sandbox_api_secret,
        'REMOTE_ADDR' => '127.0.0.12',
    ]);
    $reply = app(Kernel::class)->handle($request);
    $body = json_decode($reply->getContent(), true);

    return [
        $reply->getStatusCode(),
        $body['message'] ?? null,
        $reply->headers->get('Retry-After'),
        $reply->headers->get('X-Order-Write-RateLimit-Limit'),
        $reply->headers->get('X-Order-Write-RateLimit-Remaining'),
        $reply->headers->has('X-Request-Id'),
    ];
}

if (($argv[2] ?? '') === 'worker') {
    [$directory, $slot, $merchantId] = workerArguments($argv);
    $owner = User::findOrFail((int) $merchantId);
    waitForFixture("$directory/start");
    touch("$directory/attempt-$slot");
    marker("$directory/result-$slot", sandboxRequest($owner, 'orders', 'POST'));
    exit;
}

merchantFixture('protected-write-limit-install')->forceFill(['role' => 'admin'])->save();
$owner = merchantFixture('protected-write-limit-workers');
$owner->regenerateSandboxApiCredentials();
$owner->refresh();
Cache::put('api_track:sandbox:'.$owner->id, true, 60);
$workers = new SqlWorkers(__FILE__);
try {
    DB::beginTransaction();
    User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
    $workers->start('a', (string) $owner->id);
    $workers->start('b', (string) $owner->id);
    touch($workers->path('start'));
    $workers->assertWaiting('a', 'b');
    DB::commit();

    $results = [$workers->result('a'), $workers->result('b')];
    usort($results, fn (array $a, array $b): int => $a[0] <=> $b[0]);
    checkFixture($results[0][0] === 422 && $results[1][0] === 429
        && $results[1][1] === 'Order write rate limit exceeded.' && (int) $results[1][2] >= 1
        && (int) $results[1][2] <= 60 && array_slice($results[1], 3) === ['1', '0', true],
        'Concurrent writes did not share the budget or the 429 response contract.');
    checkFixture(sandboxRequest($owner, 'accounts', 'GET')[0] === 200 && $owner->orders()->count() === 0,
        'The supplemental limit affected reads or validation wrote an order.');
    $workers->evidence('WRITE-LIMIT-WORKERS', 'one validation response, one supplemental 429, account read passed');
} finally {
    $workers->close();
}
