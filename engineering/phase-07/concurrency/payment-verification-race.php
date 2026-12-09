<?php

declare(strict_types=1);

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\OrderService;
use App\Services\VerificationLease;
use App\Services\Verifiers\VerificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

require __DIR__.'/../../phase-01.1/concurrency/workers.php';

$app = bootWorkers($argv);
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'FAIL payment_verification_race '.$error::class.': '.$error->getMessage()."\n");
    exit(1);
});

if (($argv[2] ?? '') === 'worker') {
    [$directory, $slot, $mode, $orderId, $arg1, $arg2] = workerArguments($argv);
    $service = app(OrderService::class);
    waitForFixture("$directory/start");
    touch("$directory/attempt-$slot");

    if ($mode === 'dup_utr') {
        try {
            $order = Order::with('paymentAccount')->findOrFail((int) $orderId);
            $lease = new VerificationLease(
                orderId: $order->id,
                token: $arg1,
                generation: (int) $order->verification_generation,
                nodeId: (string) $order->verification_node_id,
                nodeInstanceId: (string) $order->verification_node_instance_id,
                pid: (int) $order->verification_pid,
                processIdentity: (string) $order->verification_process_identity,
            );
            $res = VerificationResult::fromPaytmBusiness(
                order: $order,
                amount: (string) $order->amount,
                utr: $arg2,
                txnId: 'TXN-DUP-'.strtoupper($slot),
                occurredAt: CarbonImmutable::now(),
            );
            $service->markPaid($order, $res, $lease);
            marker("$directory/result-$slot", ['status' => 'paid', 'slot' => $slot]);
        } catch (ValidationException $e) {
            marker("$directory/result-$slot", ['status' => 'rejected', 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            marker("$directory/result-$slot", ['status' => 'error', 'class' => $e::class, 'error' => $e->getMessage()]);
            exit(1);
        }
        exit;
    }

    if ($mode === 'stale_lease') {
        try {
            $order = Order::with('paymentAccount')->findOrFail((int) $orderId);
            $lease = new VerificationLease(
                orderId: $order->id,
                token: $arg1,
                generation: (int) $arg2,
                nodeId: (string) $order->verification_node_id,
                nodeInstanceId: (string) $order->verification_node_instance_id,
                pid: (int) $order->verification_pid,
                processIdentity: (string) $order->verification_process_identity,
            );
            $res = VerificationResult::fromPaytmBusiness(
                order: $order,
                amount: (string) $order->amount,
                utr: '555666777888',
                txnId: $slot === 'active' ? 'TXN-FRESH-ACTIVE' : 'TXN-STALE-OLD',
                occurredAt: CarbonImmutable::now(),
            );
            $service->markPaid($order, $res, $lease);
            marker("$directory/result-$slot", ['status' => $order->fresh()->status, 'txn_id' => $order->fresh()->provider_txn_id]);
        } catch (ValidationException $e) {
            marker("$directory/result-$slot", ['status' => 'rejected', 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            marker("$directory/result-$slot", ['status' => 'error', 'class' => $e::class, 'error' => $e->getMessage()]);
            exit(1);
        }
        exit;
    }

    if ($mode === 'budget_create') {
        try {
            $merchant = User::findOrFail((int) $orderId);
            $created = $service->create($merchant, ['amount' => $arg1, 'client_order_id' => 'conc-budget-'.$slot], Order::LIVE);
            marker("$directory/result-$slot", ['status' => 'created', 'order_no' => $created->order_no]);
        } catch (ValidationException $e) {
            marker("$directory/result-$slot", ['status' => 'rejected', 'error' => $e->getMessage()]);
        } catch (Throwable $e) {
            marker("$directory/result-$slot", ['status' => 'error', 'class' => $e::class, 'error' => $e->getMessage()]);
            exit(1);
        }
        exit;
    }

    throw new RuntimeException('Unknown payment race worker mode.');
}

function liveAccount(User $owner, ?string $limit = null): PaymentAccount
{
    $account = new PaymentAccount;
    $account->forceFill([
        'user_id' => $owner->id,
        'provider' => 'paytm_business',
        'label' => 'Concurrent Fixture',
        'upi_id' => 'conc@invalid',
        'payee_name' => 'Concurrent Payee',
        'credentials' => ['mid' => 'SYNTH-CONC-MID'],
        'is_active' => true,
        'is_default' => true,
        'daily_limit' => $limit,
    ])->save();

    return $account;
}

function attachLease(Order $order, string $token, int $gen): void
{
    Order::whereKey($order->id)->update([
        'verification_token' => $token,
        'verification_generation' => $gen,
        'verification_node_id' => 'worker-node-1',
        'verification_node_instance_id' => 'worker-inst-1',
        'verification_pid' => 4242,
        'verification_process_identity' => 'pid:4242:boot:1',
    ]);
}

// Scenario 1: Concurrent duplicate UTR markPaid across two separate processes & SQL connections
$mDup = merchantFixture('conc-dup-utr');
liveAccount($mDup, null);
$service = app(OrderService::class);
$o1 = $service->create($mDup, ['amount' => '33.00', 'client_order_id' => 'dup-1']);
$o2 = $service->create($mDup, ['amount' => '33.00', 'client_order_id' => 'dup-2']);
attachLease($o1, 'tok-1', 1);
attachLease($o2, 'tok-2', 1);

$wDup = new SqlWorkers(__FILE__);
try {
    DB::beginTransaction();
    User::whereKey($mDup->id)->lockForUpdate()->firstOrFail();
    $wDup->start('a', 'dup_utr', (string) $o1->id, 'tok-1', '998877665544');
    $wDup->start('b', 'dup_utr', (string) $o2->id, 'tok-2', '998877665544');
    touch($wDup->path('start'));
    $wDup->assertWaiting('a', 'b');
    DB::commit();

    $rA = $wDup->result('a');
    $rB = $wDup->result('b');
    $paidCount = Order::where('user_id', $mDup->id)->where('status', Order::PAID)->count();
    $outboxCount = DB::table('webhook_outbox')->whereIn('order_id', [$o1->id, $o2->id])->count();
    checkFixture($paidCount === 1 && $outboxCount === 1, "Expected 1 paid order & 1 outbox, got paid={$paidCount} outbox={$outboxCount}");
    checkFixture(([$rA['status'], $rB['status']] === ['paid', 'rejected']) || ([$rA['status'], $rB['status']] === ['rejected', 'paid']), 'Expected 1 paid + 1 rejected');
    $wDup->evidence('CONC-MARKPAID-DUP-UTR', 'one paid + one unique UTR rejection across distinct PIDs');
} finally {
    $wDup->close();
}

// Scenario 2: Concurrent stale vs active verification lease markPaid race
$mLease = merchantFixture('conc-lease-race');
liveAccount($mLease, null);
$oLease = $service->create($mLease, ['amount' => '44.00', 'client_order_id' => 'lease-1']);
attachLease($oLease, 'tok-active', 2);

$wLease = new SqlWorkers(__FILE__);
try {
    DB::beginTransaction();
    Order::whereKey($oLease->id)->lockForUpdate()->firstOrFail();
    $wLease->start('stale', 'stale_lease', (string) $oLease->id, 'tok-stale', '1');
    $wLease->start('active', 'stale_lease', (string) $oLease->id, 'tok-active', '2');
    touch($wLease->path('start'));
    $wLease->assertWaiting('stale', 'active');
    DB::commit();

    $wLease->result('stale');
    $wLease->result('active');
    $fresh = $oLease->fresh();
    $outboxLease = DB::table('webhook_outbox')->where('order_id', $oLease->id)->count();
    checkFixture($fresh->status === Order::PAID && $fresh->provider_txn_id === 'TXN-FRESH-ACTIVE' && $outboxLease === 1,
        "Lease fencing failed: status={$fresh->status} txn={$fresh->provider_txn_id} outbox={$outboxLease}");
    $wLease->evidence('CONC-STALE-LEASE', 'active generation 2 won atomic outbox; stale generation 1 ignored');
} finally {
    $wLease->close();
}

// Scenario 3: Concurrent live order creation against daily_limit budget
$mBudget = merchantFixture('conc-budget-race');
liveAccount($mBudget, '100.00');
$wBudget = new SqlWorkers(__FILE__);
try {
    DB::beginTransaction();
    User::whereKey($mBudget->id)->lockForUpdate()->firstOrFail();
    $wBudget->start('a', 'budget_create', (string) $mBudget->id, '60.00', 'unused');
    $wBudget->start('b', 'budget_create', (string) $mBudget->id, '60.00', 'unused');
    touch($wBudget->path('start'));
    $wBudget->assertWaiting('a', 'b');
    DB::commit();

    $rbA = $wBudget->result('a');
    $rbB = $wBudget->result('b');
    $ordersTotal = (int) Order::where('user_id', $mBudget->id)->count();
    checkFixture($ordersTotal === 1 && ($rbA['status'] !== $rbB['status']), "Daily limit exceeded concurrently: total={$ordersTotal}");
    $wBudget->evidence('CONC-ORDER-CREATE-BUDGET', 'strictly 1 order inside 100.00 daily limit under concurrent 60.00 creations');
} finally {
    $wBudget->close();
}
