<?php

declare(strict_types=1);

use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Support\Facades\Schema;

return [
    'CHART-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('dashboard-index-owner');
        $other = merchant('dashboard-index-other');
        account($owner);
        account($other);
        foreach ([[$owner, Order::LIVE, '10.25', 1], [$owner, Order::SANDBOX, '19.55', 1],
            [$other, Order::LIVE, '20.25', 1], [$owner, Order::LIVE, '70.01', 7]] as [$merchant, $environment, $amount, $age]) {
            $order = $service->create($merchant, ['amount' => $amount], $environment);
            if ($environment === Order::SANDBOX) {
                $service->simulateSandbox($order, 'success');
            }
            // Synthetic report rows exercise the existing filters independently of production providers.
            $order->forceFill(['status' => Order::PAID, 'paid_at' => today()->subDays($age)->addHour()])->save();
        }
        $request = \Illuminate\Http\Request::create('/dashboard');
        $request->setUserResolver(fn () => $owner);
        $data = app(\App\Http\Controllers\DashboardController::class)($request)->getData();
        same(10.25, $data['weekTotal']);
        same(80.26, $data['stats']['total_amount']);
        same(true, Schema::hasIndex('orders', 'orders_user_env_status_paid_amount'));
    }),
];
