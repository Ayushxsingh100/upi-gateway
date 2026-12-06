<?php

namespace App\Http\Middleware;

use App\Models\Order;
use App\Models\User;
use Closure;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class LimitOrderWrites
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! config('gateway.order_write_limit_enabled')) {
            return $next($request);
        }

        $merchant = $request->user();
        $environment = $request->attributes->get('payment_environment', Order::LIVE);
        $bucket = 'order-create:'.$merchant->id.':'.$environment;
        $limit = (int) config('gateway.order_write_limit_attempts', 60);
        $limiter = new RateLimiter(Cache::store('database'));

        // Serialize only the budget decision. Validation and order creation run after the lock is released.
        $retryAfter = DB::transaction(function () use ($merchant, $limiter, $bucket, $limit): ?int {
            User::whereKey($merchant->id)->lockForUpdate()->firstOrFail();
            if ($limiter->tooManyAttempts($bucket, $limit)) {
                return max(1, $limiter->availableIn($bucket));
            }

            $limiter->hit($bucket, 60);

            return null;
        }, 3);

        if ($retryAfter !== null) {
            return response()->json(['message' => 'Order write rate limit exceeded.'], 429)
                ->header('Retry-After', (string) $retryAfter)
                ->header('X-Order-Write-RateLimit-Limit', (string) $limit)
                ->header('X-Order-Write-RateLimit-Remaining', '0');
        }

        return $next($request);
    }
}
