<?php

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Services\OrderService;
use App\Services\VerificationLease;
use App\Services\Verifiers\VerificationResult;
use App\Services\WebhookOutboxService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

function merchant(string $tag): User
{
    return User::create([
        'name' => 'Synthetic '.$tag,
        'email' => $tag.'@merchant.invalid',
        'password' => 'Fixture-only password!',
        'rotation_mode' => 'default',
    ]);
}

function account(User $owner, array $attributes = []): PaymentAccount
{
    $account = new PaymentAccount;
    $account->forceFill($attributes + [
        'user_id' => $owner->id, 'provider' => 'manual', 'label' => 'Synthetic',
        'upi_id' => 'fixture@invalid', 'payee_name' => 'Synthetic Merchant',
        'is_active' => true, 'is_default' => false,
    ])->save();

    return $account;
}

function inTransaction(callable $test): Closure
{
    return static function () use ($test): void {
        DB::beginTransaction();
        try {
            fakeHttp([]);
            $test(app(OrderService::class));
            Http::assertNothingSent();
        } finally {
            DB::rollBack();
        }
    };
}

function setFixtureLease(Order $order): VerificationLease
{
    $lease = new VerificationLease($order->id, 'synthetic-lease-id', 2, 'test-node', 'test-instance', 1, 'test-process');
    $order->forceFill([
        'verification_token' => $lease->token, 'verification_generation' => $lease->generation,
        'verification_expires_at' => now()->addMinutes(2), 'verification_pid' => $lease->pid,
        'verification_node_id' => $lease->nodeId, 'verification_node_instance_id' => $lease->nodeInstanceId,
        'verification_process_identity' => $lease->processIdentity,
    ])->save();

    return $lease;
}

return [
    'SB-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('sandbox-owner');
        $account = account($owner);
        $order = $service->create($owner, ['amount' => '15.25'], Order::SANDBOX);
        same(null, $order->payment_account_id);
        same(true, $order->toApiArray()['test']);
        same(null, $order->toApiArray()['upi_intent']);
        same(true, str_contains($order->paymentUrl(), '/sandbox/pay/'));
        raises(ValidationException::class, fn () => $service->create(
            $owner, ['amount' => '15.25', 'payment_account_id' => $account->id], Order::SANDBOX
        ));
        $live = $service->create($owner, ['amount' => '15.25']);
        $error = raises(Symfony\Component\HttpKernel\Exception\HttpException::class,
            fn () => $service->simulateSandbox($live, 'success'));
        same(404, $error->getStatusCode());
        same(Order::PENDING, $live->refresh()->status);
    }),
    'SB-02' => inTransaction(function (OrderService $service): void {
        $owner = merchant('outcomes');
        $outcomes = [
            'success' => [Order::PAID, 'order.paid'], 'failed' => [Order::FAILED, 'order.failed'],
            'expired' => [Order::EXPIRED, 'order.expired'], 'pending' => [Order::PENDING, 'order.pending'],
            'timeout' => [Order::PENDING, 'order.timeout'],
        ];
        foreach ($outcomes as $outcome => [$status, $event]) {
            $order = $service->create($owner, ['amount' => '15.25'], Order::SANDBOX);
            $result = $service->simulateSandbox($order, $outcome);
            same($status, $result->status);
            same(true, $result->sandbox_simulated_at !== null);
            same($event, DB::table('webhook_outbox')->where('order_id', $order->id)->value('event'));
            raises(ValidationException::class, fn () => $service->simulateSandbox($order, $outcome));
        }
        $invalid = $service->create($owner, ['amount' => '15.25'], Order::SANDBOX);
        raises(ValidationException::class, fn () => $service->simulateSandbox($invalid, 'invalid_reference'));
        same(null, $invalid->refresh()->sandbox_simulated_at);
        same(false, DB::table('webhook_outbox')->where('order_id', $invalid->id)->exists());
    }),
    'MU-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('review');
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25']);
        $service->submitCustomerUtr($order, ' 000000000012 ');
        $order->refresh();
        same(Order::REVIEW, $order->status);
        same('000000000012', $order->customer_utr);
        same(null, $order->paid_at);
        same('order.under_review', DB::table('webhook_outbox')->where('order_id', $order->id)->value('event'));
        raises(ValidationException::class, fn () => $service->submitCustomerUtr($order, '000000000013'));
    }),
    'MU-02' => inTransaction(function (OrderService $service): void {
        $owner = merchant('approval');
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25']);
        $service->submitCustomerUtr($order, '000000000012');
        raises(ValidationException::class, fn () => $service->approveCustomerUtr($order, '000000000013', 15.25));
        raises(ValidationException::class, fn () => $service->approveCustomerUtr($order, '000000000012', 15.24));
        same(Order::REVIEW, $order->refresh()->status);
        $service->approveCustomerUtr($order, '000000000012', 15.25);
        same(Order::PAID, $order->refresh()->status);
        same('000000000012', $order->utr);
        same(1, DB::table('webhook_outbox')->where('order_id', $order->id)->where('event', 'order.paid')->count());
        $second = $service->create($owner, ['amount' => '15.25']);
        raises(ValidationException::class, fn () => $service->submitCustomerUtr($second, '000000000012'));
    }),
    'AL-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('allocation');
        $other = merchant('other');
        $foreign = account($other);
        $available = account($owner);
        $preferred = account($owner, ['is_default' => true, 'daily_limit' => '15.25']);
        $data = ['amount' => '15.25'];
        raises(ValidationException::class, fn () => $service->create($owner, $data + ['payment_account_id' => $foreign->id]));
        same($preferred->id, $service->create($owner, $data)->payment_account_id);
        raises(ValidationException::class, fn () => $service->create($owner, $data + ['payment_account_id' => $preferred->id]));
        same($available->id, $service->create($owner, $data)->payment_account_id);
    }),
    'EV-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('evidence');
        account($owner, ['provider' => 'paytm_business']);
        $order = $service->create($owner, ['amount' => '15.25']);
        $order->load('paymentAccount');
        $lease = setFixtureLease($order);
        $earlierGeneration = new VerificationLease($order->id, $lease->token, 1, $lease->nodeId,
            $lease->nodeInstanceId, $lease->pid, $lease->processIdentity);
        $occurredAt = CarbonImmutable::instance(now());
        foreach ([
            VerificationResult::fromPaytmBusiness($order, '15.24', null, 'synthetic-txn', occurredAt: $occurredAt),
            VerificationResult::fromPaytmBusiness($order, '15.25', null, 'synthetic-txn', currency: 'USD', occurredAt: $occurredAt),
            VerificationResult::fromPaytmPg($order, '15.25', null, 'synthetic-txn', occurredAt: $occurredAt),
            VerificationResult::fromPaytmBusiness($order, '15.25', null, 'synthetic-txn',
                occurredAt: $occurredAt, originalExpiresAt: $order->originalExpiryDeadline()->addSecond()),
        ] as $mismatch) {
            raises(ValidationException::class, fn () => $service->markPaid($order, $mismatch, $lease));
        }
        $valid = VerificationResult::fromPaytmBusiness($order, '15.25', '000000000012', 'synthetic-txn', occurredAt: $occurredAt);
        $service->markPaid($order, $valid, $earlierGeneration);
        same(Order::PENDING, $order->refresh()->status);
        same(0, DB::table('webhook_outbox')->where('order_id', $order->id)->count());
        $service->markPaid($order, $valid, $lease);
        same(Order::PAID, $order->refresh()->status);
        same('synthetic-txn', $order->provider_txn_id);
        same(1, DB::table('webhook_outbox')->where('order_id', $order->id)->where('event', 'order.paid')->count());
    }),
    'LR-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('late');
        account($owner, ['provider' => 'paytm_business']);
        $order = $service->create($owner, ['amount' => '15.25']);
        $order->forceFill(['status' => Order::EXPIRED, 'expires_at' => now()->subMinute()])->save();
        $order->load('paymentAccount');
        $lease = setFixtureLease($order);
        $evidence = VerificationResult::fromPaytmBusiness($order, '15.25', null, 'synthetic-late',
            occurredAt: CarbonImmutable::instance(now()));
        $grace = config('gateway.late_payment_grace_hours');
        config(['gateway.late_payment_grace_hours' => 0]);
        try {
            raises(ValidationException::class, fn () => $service->markPaid($order, $evidence, $lease));
        } finally {
            config(['gateway.late_payment_grace_hours' => $grace]);
        }
        same(Order::EXPIRED, $order->refresh()->status);
        $service->markPaid($order, $evidence, $lease);
        same(Order::PAID, $order->refresh()->status);
    }),
    'WH-01' => inTransaction(function (OrderService $service): void {
        $order = $service->create(merchant('atomic'), ['amount' => '15.25'], Order::SANDBOX);
        DB::beginTransaction();
        try {
            $service->simulateSandbox($order, 'success');
            $outbox = DB::table('webhook_outbox')->where('order_id', $order->id);
            $stored = $outbox->first();
            $event = json_decode($stored->payload, true, flags: JSON_THROW_ON_ERROR);
            same('order.paid', $stored->event);
            same('sandbox', $stored->environment);
            same($stored->event_id, $event['event_id']);
            same(1, $event['event_sequence']);
            same('15.25', $event['data']['amount']);
            same(true, $event['data']['test']);
            app(WebhookOutboxService::class)->record($order->refresh(), 'order.paid');
            same(1, $outbox->count());
        } finally {
            DB::rollBack();
        }
        same(Order::PENDING, $order->refresh()->status);
        same(false, DB::table('webhook_outbox')->where('order_id', $order->id)->exists());
    }),
];
