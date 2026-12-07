<?php

declare(strict_types=1);

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;

return [
    'ORDER-LIST-01' => inTransaction(function (OrderService $orders): void {
        $owner = merchant('history-owner');
        $other = merchant('history-other-merchant');
        account($owner);
        $zero = $orders->create($owner, ['amount' => '12.01', 'client_order_id' => '0'], Order::SANDBOX);
        $orders->create($owner, ['amount' => '12.01', 'client_order_id' => '0'], Order::LIVE);
        $orders->create($other, ['amount' => '12.01', 'client_order_id' => '0'], Order::SANDBOX);
        $latest = $orders->create($owner, ['amount' => '12.01', 'client_order_id' => 'different'], Order::SANDBOX);
        $zero->forceFill(['created_at' => $latest->created_at])->save();

        $view = function (array $query) use ($owner): array {
            $request = Request::create('/orders', 'GET', $query + ['environment' => Order::SANDBOX]);
            $request->setUserResolver(fn () => $owner);

            return app(OrderController::class)->index($request)->getData();
        };
        $filtered = $view(['q' => '0', 'status' => Order::PENDING]);
        same('0', $filtered['search']);
        same([$zero->id], $filtered['orders']->pluck('id')->all());
        same(2, (int) $filtered['counts'][Order::PENDING]);
        foreach (['environment=sandbox', 'q=0', 'status=pending'] as $filter) {
            same(true, str_contains($filtered['orders']->url(2), $filter));
        }
        same(0, $view(['q' => 'missing'])['orders']->total());

        $malformed = $view(['q' => ['ignored'], 'status' => ['ignored']]);
        same('', $malformed['search']);
        same('', $malformed['status']);
        same([$latest->id, $zero->id], $malformed['orders']->pluck('id')->all());
        same(1, $view(['environment' => Order::LIVE, 'q' => '0'])['orders']->total());
    }),
];
