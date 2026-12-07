<?php

declare(strict_types=1);

use App\Http\Controllers\OrderController;
use App\Models\Order;
use App\Services\OrderService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

return [
    'ORDER-DATES-01' => inTransaction(function (OrderService $orders): void {
        $owner = merchant('date-owner');
        $other = merchant('date-other');
        account($owner);
        $seed = static function ($merchant, string $date, string $environment = Order::SANDBOX) use ($orders): Order {
            $order = $orders->create($merchant, ['amount' => '12.01'], $environment);
            $order->forceFill(['created_at' => $date])->save();

            return $order;
        };
        $seed($owner, '2026-01-01 23:59:59');
        $first = $seed($owner, '2026-01-02 00:00:00');
        $last = $seed($owner, '2026-01-02 23:59:59');
        $seed($owner, '2026-01-03 00:00:00');
        $seed($owner, '2026-01-02 12:00:00', Order::LIVE);
        $seed($other, '2026-01-02 12:00:00');

        $view = static function (array $query) use ($owner): array {
            $request = Request::create('/orders', 'GET', ['environment' => Order::SANDBOX, 'status' => Order::PENDING] + $query);
            $request->setUserResolver(fn () => $owner);

            return app(OrderController::class)->index($request)->getData();
        };
        $sameDay = $view(['date_from' => '2026-01-02', 'date_to' => '2026-01-02']);
        same([$last->id, $first->id], $sameDay['orders']->pluck('id')->all());
        same('', $sameDay['dateError']);
        same(true, str_contains($sameDay['orders']->url(2), 'date_to=2026-01-02'));
        foreach ([
            ['date_from' => '2026-02-30'],
            ['date_from' => '2026-01-03', 'date_to' => '2026-01-02'],
            ['date_to' => ['2026-01-02']],
        ] as $bad) {
            $invalid = $view($bad);
            same(0, $invalid['orders']->total());
            same(true, $invalid['dateError'] !== '');
        }
    }),
    'HISTORY-01' => inTransaction(function (OrderService $service): void {
        $owner = merchant('history-page-owner');
        $other = merchant('history-page-other');
        $order = $service->create($owner, ['amount' => '12.01'], Order::SANDBOX);
        $otherOrder = $service->create($other, ['amount' => '12.01'], Order::SANDBOX);
        $base = ['order_id' => $order->id, 'event' => 'synthetic.receipt', 'url' => 'https://receipt.invalid',
            'payload' => '{"private_fixture":true}', 'success' => true, 'response_code' => 204, 'created_at' => now(), 'updated_at' => now()];
        DB::table('webhook_logs')->insert(array_fill(0, 20, $base));
        DB::table('archived_webhook_logs')->insert(array_map(fn (int $id) => ['id' => $id] + $base, range(10001, 10013)));
        DB::table('webhook_logs')->insert(['order_id' => $otherOrder->id] + $base);
        $view = static function (int $page) use ($owner, $order): array {
            $request = Request::create('/orders/'.$order->id, 'GET', ['webhooks_page' => $page]);
            $request->setUserResolver(fn () => $owner);

            return app(OrderController::class)->show($request, $order)->getData();
        };
        $first = $view(1)['webhookHistory'];
        $second = $view(2)['webhookHistory'];
        same(33, $first->total());
        same(25, $first->count());
        same(8, $second->count());
        same(10013, (int) $first->items()[0]->id);
        same(204, (int) $first->items()[0]->response_code);
        same(false, property_exists($first->items()[0], 'payload'));
        same(true, str_contains($first->url(2), 'webhooks_page=2'));
        same(21, DB::table('webhook_logs')->count());
        same(13, DB::table('archived_webhook_logs')->count());
    }),
];
