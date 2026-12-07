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
    'WRITE-LIMIT-02' => inTransaction(function (): void {
        $merchant = merchant('protected-rate-replay');
        $auth = app(\App\Http\Middleware\AuthenticateApiKey::class);
        $gate = app(LimitOrderWrites::class);
        $api = app(\App\Http\Controllers\Api\OrderApiController::class);
        $credentials = $merchant->regenerateSandboxApiCredentials();
        $settings = [
            'gateway.order_write_limit_enabled' => true,
            'gateway.order_write_limit_attempts' => 2,
            'gateway.api_key_rate_limit' => 20,
            'gateway.api_ip_rate_limit' => 20,
        ];
        $original = app('config')->getMany(array_keys($settings));
        $send = static function () use ($auth, $gate, $api, $credentials) {
            $request = \Illuminate\Http\Request::create('/api/v1/orders', 'POST', [
                'amount' => '10.01',
                'client_order_id' => 'fixture-limit-replay',
            ], server: ['REMOTE_ADDR' => '127.0.0.67']);
            $request->headers->set('X-Api-Key', $credentials['key']);
            $request->headers->set('X-Api-Secret', $credentials['secret']);
            $request->headers->set('Idempotency-Key', 'fixture-limit-replay-01');

            return $auth->handle($request, fn ($request) => $gate->handle($request, $api->store(...)));
        };

        try {
            config($settings);
            $created = $send();
            $replay = $send();
            same(201, $created->getStatusCode());
            same(200, $replay->getStatusCode());
            same($created->getData(true), $replay->getData(true));
            $supplemental = $send();
            same(429, $supplemental->getStatusCode());
            same('Order write rate limit exceeded.', $supplemental->getData(true)['message']);
            same('2', $supplemental->headers->get('X-Order-Write-RateLimit-Limit'));

            config(['gateway.api_key_rate_limit' => 2]);
            $sharedKey = $send();
            same(429, $sharedKey->getStatusCode());
            same('Rate limit exceeded for this API key.', $sharedKey->getData(true)['message']);
            same(false, $sharedKey->headers->has('X-Order-Write-RateLimit-Limit'));

            config(['gateway.api_key_rate_limit' => 20, 'gateway.api_ip_rate_limit' => 2]);
            $sharedIp = $send();
            same(429, $sharedIp->getStatusCode());
            same('Rate limit exceeded for this IP.', $sharedIp->getData(true)['message']);
            same(false, $sharedIp->headers->has('X-Order-Write-RateLimit-Limit'));
            same(1, $merchant->orders()->count());
        } finally {
            config($original);
            \Illuminate\Support\Facades\RateLimiter::clear('api-ip:127.0.0.67');
            \Illuminate\Support\Facades\RateLimiter::clear('api-key:sandbox:'.$merchant->id);
        }
    }),
];
