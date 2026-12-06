<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OrderApiController;
use App\Models\Order;
use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

function protectedOrderRequest(User $merchant, string $environment, array $body, ?string $key = null): Request
{
    $request = Request::create('/api/v1/orders', 'POST', $body);
    $request->setUserResolver(fn () => $merchant);
    $request->attributes->set('payment_environment', $environment);
    if ($key !== null) {
        $request->headers->set('Idempotency-Key', $key);
    }

    return $request;
}

return [
    'IDEMPOTENCY-01' => inTransaction(function (): void {
        $owner = merchant('protected-idempotency-owner');
        $other = merchant('protected-idempotency-other');
        account($owner);
        $api = app(OrderApiController::class);
        $body = ['amount' => '15.20', 'client_order_id' => 'fixture-ref'];
        $key = 'Fixture.Order-Key_01';
        $submit = fn (array $body, ?string $key, ?User $merchant = null, string $environment = Order::SANDBOX) =>
            $api->store(protectedOrderRequest($merchant ?? $owner, $environment, $body, $key));

        $created = $submit($body, $key);
        same(201, $created->getStatusCode());
        $orderNumber = $created->getData(true)['data']['order_id'];
        Order::where('order_no', $orderNumber)->update(['note' => 'changed after creation']);
        $replayed = $submit(['amount' => '15.2', 'note' => null, 'client_order_id' => 'fixture-ref'], $key);
        same(200, $replayed->getStatusCode());
        same($orderNumber, $replayed->getData(true)['data']['order_id']);
        same($owner->orders()->where('order_no', $orderNumber)->sole()->toApiArray(), $replayed->getData(true)['data']);

        $conflict = $submit(['note' => 'different'] + $body, $key);
        same(409, $conflict->getStatusCode());
        same(['message' => 'This idempotency key was already used for a different request.'], $conflict->getData(true));
        same(1, $owner->orders()->count());

        foreach ([null, 'different-key-001'] as $differentKey) {
            $exception = raises(ValidationException::class, fn () => $submit($body, $differentKey));
            same(['client_order_id'], array_keys($exception->errors()));
        }

        same(201, $submit(['client_order_id' => 'case-distinct'] + $body, strtolower($key))->getStatusCode());
        same(201, $submit($body, $key, $other)->getStatusCode());
        same(201, $submit($body, $key, $owner, Order::LIVE)->getStatusCode());
        same(201, $submit(['client_order_id' => 'legacy-order'] + $body, null)->getStatusCode());
        same(4, DB::table('order_idempotency_keys')->count());
        same(0, DB::table('webhook_outbox')->whereIn('order_id', $owner->orders()->select('id'))->count());

        $primaryKey = Order::where('order_no', $orderNumber)->sole()->id;
        raises(QueryException::class, fn () => DB::table('orders')->where('id', $primaryKey)->delete());
        $migration = require base_path('database/migrations/2026_12_06_000001_create_order_idempotency_keys.php');
        raises(RuntimeException::class, fn () => $migration->down());
    }),
    'IDEMPOTENCY-02' => inTransaction(function (): void {
        $owner = merchant('protected-idempotency-invalid');
        $api = app(OrderApiController::class);
        $body = ['amount' => '15.25', 'client_order_id' => 'fixture-validation'];
        foreach (['', 'short', str_repeat('k', 129), 'invalid fixture key', 'fixture-INVALID,fixture-KEY'] as $key) {
            $error = raises(ValidationException::class,
                fn () => $api->store(protectedOrderRequest($owner, Order::SANDBOX, $body, $key)));
            same(['Idempotency-Key'], array_keys($error->errors()));
        }
        $request = protectedOrderRequest($owner, Order::SANDBOX, $body);
        $request->headers->set('Idempotency-Key', ['fixture-valid-key-001', 'fixture-valid-key-002']);
        raises(ValidationException::class, fn () => $api->store($request));
        $key = 'fixture-valid-key-001';
        raises(ValidationException::class,
            fn () => $api->store(protectedOrderRequest($owner, Order::SANDBOX, ['amount' => '0.01'] + $body, $key)));
        same(0, DB::table('order_idempotency_keys')->count());
        same(0, $owner->orders()->count());
        same(201, $api->store(protectedOrderRequest($owner, Order::SANDBOX, $body, $key))->getStatusCode());
    }),
];
