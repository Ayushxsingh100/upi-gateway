<?php

declare(strict_types=1);

use App\Models\User;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__.'/workers.php';

$app = bootWorkers($argv);

function requestOrder(User $merchant, string $reference, string $key, string $amount): array
{
    $request = Request::create('/api/v1/orders', 'POST',
        ['amount' => $amount, 'client_order_id' => $reference], server: [
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_API_KEY' => $merchant->sandbox_api_key,
            'HTTP_X_API_SECRET' => $merchant->sandbox_api_secret,
            'HTTP_IDEMPOTENCY_KEY' => $key,
            'REMOTE_ADDR' => '127.0.0.9',
        ]);
    $reply = app(Kernel::class)->handle($request);
    $json = json_decode($reply->getContent(), true);

    return [$reply->getStatusCode(), $json['data']['order_id'] ?? null, $json['message'] ?? null];
}

if (($argv[2] ?? '') === 'worker') {
    [$directory, $slot, $merchantId, $reference, $key, $amount] = workerArguments($argv);
    $merchant = User::findOrFail((int) $merchantId);
    waitForFixture("$directory/start");
    touch("$directory/attempt-$slot");
    marker("$directory/result-$slot", requestOrder($merchant, $reference, $key, $amount));
    exit;
}

merchantFixture('protected-idempotency-install')->forceFill(['role' => 'admin'])->save();
foreach ([false, true] as $conflicting) {
    $mode = $conflicting ? 'conflict' : 'equal';
    $owner = merchantFixture('protected-race-'.$mode);
    $owner->regenerateSandboxApiCredentials();
    $owner->refresh();
    Cache::put('api_track:sandbox:'.$owner->id, true, 60);
    $reference = 'concurrent-'.$mode;
    $key = 'synthetic-idempotency-'.$mode;
    $workers = new SqlWorkers(__FILE__);
    try {
        DB::beginTransaction();
        User::whereKey($owner->id)->lockForUpdate()->firstOrFail();
        $workers->start('a', (string) $owner->id, $reference, $key, '12.00');
        $workers->start('b', (string) $owner->id, $reference, $key, $conflicting ? '13.00' : '12.00');
        touch($workers->path('start'));
        $workers->assertWaiting('a', 'b');
        DB::commit();

        $results = [$workers->result('a'), $workers->result('b')];
        usort($results, fn (array $a, array $b): int => $a[0] <=> $b[0]);
        $order = $owner->orders()->sole();
        checkFixture(DB::table('order_idempotency_keys')->where('user_id', $owner->id)->count() === 1
            && DB::table('webhook_outbox')->where('order_id', $order->id)->count() === 0, 'The concurrent request changed order/outbox cardinality.');
        if ($conflicting) {
            checkFixture($results[0][0] === 201 && $results[0][1] === $order->order_no && $results[1] ===
                [409, null, 'This idempotency key was already used for a different request.'], 'Conflicting requests did not yield one creation and one conflict.');
        } else {
            checkFixture($results[0] === [200, $order->order_no, null] && $results[1] === [201, $order->order_no, null],
                'Identical requests did not return the same order.');
        }

        checkFixture(requestOrder($owner, $reference, $key, (string) $order->amount) === [200, $order->order_no, null],
            'Replay after a lost response did not recover the order.');
        $workers->evidence('P3-C03 '.$mode, 'one order and reservation; statuses '.implode(',', array_column($results, 0)));
    } finally {
        $workers->close();
    }
}
