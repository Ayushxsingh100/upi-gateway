<?php

declare(strict_types=1);

use App\Http\Middleware\LimitOrderWrites;
use App\Models\Order;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

return [
    'WRITE-LIMIT-01' => inTransaction(function (): void {
        $owner = merchant('protected-rate-owner');
        $other = merchant('protected-rate-other');
        $gate = app(LimitOrderWrites::class);
        $old = config('gateway.order_write_limit_enabled');
        $max = config('gateway.order_write_limit_attempts');
        $start = now();
        $pass = fn () => response()->json(['message' => 'Validation fixture'], 422);
        $live = protectedOrderRequest($owner, Order::LIVE, []);
        $sandbox = protectedOrderRequest($owner, Order::SANDBOX, []);
        same(false, $old);
        same(60, $max);
        try {
            $open = $gate->handle($live, $pass);
            same(422, $open->getStatusCode());
            same(false, $open->headers->has('X-Order-Write-RateLimit-Limit'));
            same(0, DB::table('cache')->count());
            config(['gateway.order_write_limit_enabled' => true, 'gateway.order_write_limit_attempts' => 2]);

            same(422, $gate->handle($live, $pass)->getStatusCode());
            Carbon::setTestNow($start->copy()->addSeconds(59));
            same(422, $gate->handle($live, $pass)->getStatusCode());
            $blocked = $gate->handle($live, $pass);
            same(429, $blocked->getStatusCode());
            same(['message' => 'Order write rate limit exceeded.'], $blocked->getData(true));
            same('2', $blocked->headers->get('X-Order-Write-RateLimit-Limit'));
            same('0', $blocked->headers->get('X-Order-Write-RateLimit-Remaining'));
            same('1', $blocked->headers->get('Retry-After'));
            same(422, $gate->handle($sandbox, $pass)->getStatusCode());
            same(422, $gate->handle(protectedOrderRequest($other, Order::LIVE, []), $pass)->getStatusCode());
            Carbon::setTestNow($start->copy()->addSeconds(60));
            same(422, $gate->handle($live, $pass)->getStatusCode());

            $routes = collect(app('router')->getRoutes()->getRoutes())->filter(
                fn ($route) => in_array(LimitOrderWrites::class, $route->gatherMiddleware(), true)
            );
            same(1, $routes->count());
            same('api/v1/orders', $routes->sole()->uri());
            same(['POST'], $routes->sole()->methods());
        } finally {
            Carbon::setTestNow($start);
            config(['gateway.order_write_limit_enabled' => $old, 'gateway.order_write_limit_attempts' => $max]);
        }
    }),
];
