<?php

declare(strict_types=1);

use App\Http\Controllers\CheckoutController;
use App\Http\Controllers\Api\AccountApiController;
use App\Http\Controllers\Admin\AdminController;
use App\Http\Controllers\Api\OrderApiController;
use App\Http\Controllers\OrderController;
use App\Http\Middleware\AuthenticateApiKey;
use App\Http\Middleware\EnsureAdmin;
use App\Http\Middleware\RedirectIfInstalled;
use App\Jobs\SendWebhook;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Models\VerificationLeaseRecoveryAudit;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\VerificationProcessInspector;
use App\Services\Verifiers\VerificationResult;
use App\Services\WebhookOutboxDispatcher;
use App\Services\WebhookRetentionService;
use App\Support\InstallationManager;
use App\Support\SafeUrl;
use App\Support\WebhookSignature;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Encryption\Encrypter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

function reconciliationTransaction(callable $case): Closure
{
    return static function () use ($case): void {
        DB::beginTransaction();
        try {
            fakeHttp([]);
            $case(app(OrderService::class));
        } finally {
            DB::rollBack();
            app()->forgetInstance(SafeUrl::class);
        }
    };
}

function hostedOrder(OrderService $service, string $tag): Order
{
    $owner = merchant($tag);
    account($owner, ['provider' => 'phonepe_pg', 'credentials' => [
        'environment' => 'production', 'client_id' => 'fixture-client', 'client_version' => '1',
        'client_secret' => 'synthetic-secret',
    ]]);
    return $service->create($owner, ['amount' => '15.25']);
}

function checkoutResponse(string $url): void
{
    phonepeConfig();
    Cache::store('array')->flush();
    fakeHttp([
        'https://phonepe.invalid/token' => Http::response(['access_token' => 'fixture-token']),
        'https://phonepe.invalid/checkout/v2/pay' => Http::response(['redirectUrl' => $url]),
    ]);
}

function merchantKey(User $owner, bool $sandbox = false): array
{
    return $sandbox ? $owner->regenerateSandboxApiCredentials() : $owner->regenerateApiCredentials();
}

function merchantRequest(array $key, callable $controller, array $body = [], string $ip = '127.0.0.31')
{
    $request = Request::create('/api/v1/orders', $body ? 'POST' : 'GET', $body, server: [
        'HTTP_X_API_KEY' => $key['key'], 'HTTP_X_API_SECRET' => $key['secret'],
        'REMOTE_ADDR' => $ip, 'HTTP_ACCEPT' => 'application/json',
    ]);
    return app(AuthenticateApiKey::class)->handle($request, $controller);
}

function sandboxEvent(OrderService $service, User $owner): array
{
    $order = $service->create($owner, ['amount' => '15.25'], Order::SANDBOX);
    $service->simulateSandbox($order, 'success');
    return [$order->refresh(), WebhookOutbox::where('order_id', $order->id)->sole()];
}

return [
    'AMOUNT-01' => inTransaction(function (): void {
        $owner = merchant('phase3-precision');
        account($owner, ['daily_limit' => null]);
        $create = static function (string $amount) use ($owner) {
            $request = Request::create('/orders', 'POST', ['amount' => $amount]);
            $request->setUserResolver(fn () => $owner);
            return app(OrderController::class)->store($request);
        };

        foreach (['1.00', '1.01', '100000.00'] as $amount) {
            $create($amount);
            $order = $owner->orders()->orderByDesc('id')->firstOrFail();
            same($amount, (string) $order->amount);
            parse_str(parse_url($order->upiIntentUrl(), PHP_URL_QUERY), $query);
            same($amount, $query['am']);
            same(200, app(CheckoutController::class)->qr($order)->getStatusCode());
        }
        foreach (['0.99', '1.001', '100000.01', '1e1', 'invalid'] as $amount) {
            $error = raises(ValidationException::class, fn () => $create($amount));
            same(true, array_key_exists('amount', $error->errors()));
        }
        same(3, $owner->orders()->count());
    }),
    'MU-03' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-review');
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25']);
        $deadline = $order->originalExpiryDeadline()->timestamp;
        for ($attempt = 1; $attempt <= Order::MAX_UTR_ATTEMPTS; $attempt++) {
            $service->submitCustomerUtr($order, '000000000012');
            $order = $service->rejectCustomerUtr($order, 'Synthetic rejection');
            same($attempt, $order->utr_attempts);
            same($deadline, $order->originalExpiryDeadline()->timestamp);
            same($attempt === Order::MAX_UTR_ATTEMPTS ? Order::EXPIRED : Order::PENDING, $order->status);
        }
        raises(ValidationException::class, fn () => $service->submitCustomerUtr($order, '000000000012'));
        same(1, DB::table('webhook_outbox')->where('order_id', $order->id)->where('event', 'order.expired')->count());
        $foreign = Request::create('/');
        $foreign->setUserResolver(fn () => merchant('phase11-foreign'));
        same(404, raises(HttpException::class, fn () => app(OrderController::class)->markPaid($foreign, $order))->getStatusCode());
    }),
    'QR-03' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-redirect');
        $owner->update(['redirect_domains' => ['merchant.invalid']]);
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25', 'redirect_url' => 'https://merchant.invalid/return']);
        $order->forceFill(['status' => Order::PAID])->save();
        $redirect = app(CheckoutController::class)->show($order->fresh());
        same('merchant.invalid', parse_url($redirect->getTargetUrl(), PHP_URL_HOST));
        parse_str((string) parse_url($redirect->getTargetUrl(), PHP_URL_QUERY), $params);
        same($order->order_no, $params['order_id']);
        same(Order::PAID, $params['status']);
        $owner->update(['redirect_domains' => []]);
        same('pay', app(CheckoutController::class)->show($order->fresh())->name());
    }),
    'HC-01' => reconciliationTransaction(function (OrderService $service): void {
        $order = hostedOrder($service, 'phase11-reload');
        $url = 'https://phonepe.invalid/fixture-redirect';
        checkoutResponse($url);
        $controller = app(CheckoutController::class);
        same($url, $controller->start($order)->getTargetUrl());
        same($url, $controller->start($order->fresh())->getTargetUrl());
        Http::assertSentCount(2);
        $stored = $order->refresh()->provider_checkout;
        same($order->payment_account_id, $stored['payment_account_id']);
        same(Order::LIVE, $stored['payment_environment']);
        same('phonepe_pg', $stored['provider']);
        $order->forceFill(['provider_checkout' => ['expires_at' => now()->timestamp + 30] + $stored])->save();
        same($url, $controller->start($order->fresh())->getTargetUrl());
        Http::assertSentCount(3);
    }),
    'HC-02' => reconciliationTransaction(function (OrderService $service): void {
        $order = hostedOrder($service, 'phase11-unsafe-destination');
        checkoutResponse('http://phonepe.invalid/fixture-redirect');
        $controller = app(CheckoutController::class);
        same(route('pay.show', $order), $controller->start($order)->getTargetUrl());
        same(null, $order->refresh()->provider_checkout);
        $order->forceFill(['expires_at' => now()->subSecond()])->save();
        same(route('pay.show', $order), $controller->start($order->fresh())->getTargetUrl());
        Http::assertSentCount(2);
    }),
    'HC-03' => reconciliationTransaction(function (OrderService $service): void {
        $order = hostedOrder($service, 'phase11-rollback');
        $url = 'https://phonepe.invalid/fixture-redirect';
        checkoutResponse($url);
        $controller = app(CheckoutController::class);
        DB::beginTransaction();
        try {
            same($url, $controller->start($order)->getTargetUrl());
            same($url, $order->fresh()->provider_checkout['url']);
        } finally {
            DB::rollBack();
        }
        same(null, $order->fresh()->provider_checkout);
        same($url, $controller->start($order->fresh())->getTargetUrl());
        $creates = Http::recorded(fn ($request) => str_ends_with($request->url(), '/checkout/v2/pay'))->values();
        same(2, $creates->count());
        same($order->order_no, $creates[0][0]->data()['merchantOrderId']);
        same($creates[0][0]->data()['merchantOrderId'], $creates[1][0]->data()['merchantOrderId']);
    }),
    'EV-02' => inTransaction(function (OrderService $service): void {
        $merchant = merchant('phase11-utr-a');
        $other = merchant('phase11-utr-b');
        account($merchant);
        account($other);
        $order = $service->create($merchant, ['amount' => '15.25']);
        $within = $service->create($merchant, ['amount' => '15.25']);
        $outside = $service->create($other, ['amount' => '15.25']);
        $order->forceFill(['utr' => '000000000012'])->save();
        raises(UniqueConstraintViolationException::class,
            fn () => $within->forceFill(['utr' => '000000000012'])->save());
        $outside->forceFill(['utr' => '000000000012'])->save();
        same(null, $within->refresh()->utr);
        same('000000000012', $outside->refresh()->utr);
    }),
    'EV-03' => inTransaction(function (OrderService $service): void {
        $factories = [
            'paytm_business' => 'fromPaytmBusiness', 'paytm_pg' => 'fromPaytmPg', 'phonepe_pg' => 'fromPhonePePg',
        ];
        foreach ($factories as $provider => $factory) {
            $owner = merchant('phase11-clock-'.$provider);
            account($owner, ['provider' => $provider, 'credentials' => ['environment' => 'production']]);
            $order = $service->create($owner, ['amount' => '15.25']);
            $order->load('paymentAccount');
            $lease = setFixtureLease($order);
            $edge = CarbonImmutable::instance(now())->addSeconds((int) config('gateway.evidence_clock_skew_seconds'));
            $tooLate = VerificationResult::$factory($order, '15.25', null, 'synthetic-clock',
                occurredAt: $edge->addSecond());
            raises(ValidationException::class, fn () => $service->markPaid($order, $tooLate, $lease));
            same(Order::PENDING, $order->refresh()->status);
            $valid = VerificationResult::$factory($order, '15.25', null, 'synthetic-clock', occurredAt: $edge);
            same(Order::PAID, $service->markPaid($order, $valid, $lease)->status);
        }
    }),
    'EV-04' => inTransaction(function (): void {
        $request = Request::create('/');
        $owner = merchant('phase11-admin-denied');
        $request->setUserResolver(fn () => $owner);
        $guard = app(EnsureAdmin::class);
        same(403, raises(HttpException::class, fn () => $guard->handle($request, fn () => response('passed')))->getStatusCode());
        $route = app('router')->getRoutes()->getByName('admin.orders.manual-payment-override');
        same(true, in_array('can:manual-payment-override', $route->gatherMiddleware(), true));
        same(false, method_exists(App\Http\Controllers\Admin\AdminController::class, 'authorize'));
    }),
    'LR-02' => inTransaction(function (OrderService $service): void {
        $inspector = app(VerificationProcessInspector::class);
        same(VerificationProcessInspector::UNKNOWN, $inspector->status('unattested-foreign-node', 'foreign-instance', 1, 'fixture'));
        same(VerificationProcessInspector::UNKNOWN, $inspector->status($inspector->nodeId(), 'different-instance', 1, 'fixture'));
        $order = hostedOrder($service, 'phase11-unknown-process');
        $lease = setFixtureLease($order);
        $order->forceFill(['verification_expires_at' => now()->subMinute()])->save();
        same(null, $service->acquireVerificationLease($order));
        same($lease->token, $order->refresh()->verification_token);
        same($lease->generation, $order->verification_generation);
    }),
    'LR-03' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-scheduler');
        account($owner);
        $manual = $service->create($owner, ['amount' => '15.25']);
        $sandbox = $service->create($owner, ['amount' => '15.25'], Order::SANDBOX);
        $provider = hostedOrder($service, 'phase11-scheduler-hosted');
        foreach ([$manual, $sandbox, $provider] as $order) {
            $order->forceFill(['status' => Order::EXPIRED, 'expires_at' => now()->subMinute()])->save();
        }
        same([$provider->id], Order::query()->recoverableExpired()->pluck('id')->all());
        same(Order::EXPIRED, $service->check($manual)->status);
        same(Order::EXPIRED, $service->check($sandbox)->status);
    }),
    'LEASE-01' => inTransaction(function (OrderService $service): void {
        $order = hostedOrder($service, 'phase3-lease-recovery');
        $lease = setFixtureLease($order);
        $order->forceFill([
            'status' => Order::EXPIRED,
            'expires_at' => now()->subDays(2),
            'verification_expires_at' => now()->subMinute(),
        ])->save();
        $arguments = [
            'order' => (string) $order->id,
            'execution' => $lease->token,
            'generation' => (string) $lease->generation,
            'operator' => 'fixture operator',
            'reason' => 'fixture shutdown was confirmed',
            '--confirm-stopped' => true,
        ];
        same(1, Artisan::call('orders:recover-verification-lease', $arguments + ['--confirm-node-shutdown' => true]));
        $order->forceFill(['expires_at' => now()->subMinute()])->save();
        same(1, Artisan::call('orders:recover-verification-lease', $arguments));
        same($lease->token, $order->fresh()->verification_token);
        same(0, Artisan::call('orders:recover-verification-lease', $arguments + ['--confirm-node-shutdown' => true]));
        $order->refresh();
        same(null, $order->verification_token);
        same($lease->generation, $order->verification_generation);
        same($lease->generation, (int) VerificationLeaseRecoveryAudit::where('order_id', $order->id)->sole()->previous_generation);
        same(Order::EXPIRED, $order->status);
        same(false, WebhookOutbox::where('order_id', $order->id)->exists());
        same($lease->generation + 1, $service->acquireVerificationLease($order)?->generation);
    }),
    'BUDGET-01' => inTransaction(function (OrderService $service): void {
        $order = hostedOrder($service, 'phase3-allocation-overage');
        $order->forceFill(['status' => Order::EXPIRED, 'expires_at' => now()->subMinute()])->save();
        $order->paymentAccount->update(['daily_limit' => '1.00']);
        raises(ValidationException::class, fn () => $service->create($order->user, [
            'amount' => '15.25', 'payment_account_id' => $order->payment_account_id,
        ]));
        $lease = setFixtureLease($order);
        $evidence = VerificationResult::fromPhonePePg($order, '15.25', null, 'synthetic-overage',
            occurredAt: CarbonImmutable::instance(now()));
        same(Order::PAID, $service->markPaid($order, $evidence, $lease)->status);
        same(1, WebhookOutbox::where('order_id', $order->id)->where('event', 'order.paid')->count());
    }),
    'SCHED-01' => inTransaction(function (OrderService $service): void {
        Cache::forget('scheduler:orders:pending-cursor');
        $previous = config('gateway.pending_verification_batch_size');
        config(['gateway.pending_verification_batch_size' => 1]);
        try {
            $blocked = [];
            foreach (['a', 'b'] as $suffix) {
                $order = hostedOrder($service, 'phase3-scheduler-blocked-'.$suffix);
                setFixtureLease($order);
                $blocked[] = $order;
            }
            $eligible = $service->create(merchant('phase3-scheduler-suffix'), ['amount' => '15.25'], Order::SANDBOX);
            $eligible->forceFill(['expires_at' => now()->subMinute()])->save();

            for ($i = 0; $i < 3; $i++) {
                same(0, Artisan::call('orders:check-pending'));
            }
            same(Order::EXPIRED, $eligible->fresh()->status);
            foreach ($blocked as $order) {
                same(Order::PENDING, $order->fresh()->status);
                same(null, $order->fresh()->last_checked_at);
            }
        } finally {
            config(['gateway.pending_verification_batch_size' => $previous]);
            Cache::forget('scheduler:orders:pending-cursor');
        }
    }),
    'SB-03' => reconciliationTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-sandbox-webhook');
        $owner->forceFill([
            'webhook_url' => 'https://live.merchant.invalid/hook', 'webhook_secret' => 'synthetic-live-secret',
        ])->save();
        [$order, $blocked] = sandboxEvent($service, $owner);
        (new SendWebhook($order, $blocked->event, $blocked->event_id))->handle();
        same('configuration_missing', $blocked->refresh()->last_error);
        Http::assertNothingSent();

        $owner->forceFill([
            'sandbox_webhook_url' => 'https://sandbox.merchant.invalid/hook', 'sandbox_webhook_secret' => 'synthetic-sandbox-secret',
        ])->save();
        [$order, $event] = sandboxEvent($service, $owner);
        app()->instance(SafeUrl::class, new SafeUrl(static fn () => ['93.184.216.34']));
        fakeHttp(['https://sandbox.merchant.invalid/hook' => Http::response([], 200)]);
        (new SendWebhook($order, $event->event, $event->event_id))->handle();
        Http::assertSentCount(1);
        $request = requestAt();
        same('https://sandbox.merchant.invalid/hook', $request->url());
        same(true, $request->data()['data']['test']);
        $signature = $request->header('X-Signature')[0];
        same(true, WebhookSignature::verify($request->body(), $signature, 'synthetic-sandbox-secret'));
        same(false, WebhookSignature::verify($request->body(), $signature, 'synthetic-live-secret'));
        same('delivered', $event->refresh()->status);
    }),
    'API-01' => inTransaction(function (): void {
        $active = merchant('phase11-api-active');
        $ownedAccount = account($active);
        $inactive = merchant('phase11-api-inactive');
        $inactive->update(['is_active' => false]);
        $route = app(AccountApiController::class)->index(...);
        $denied = merchantRequest(['key' => 'unknown', 'secret' => 'synthetic'], $route);
        same(401, $denied->getStatusCode());
        same(true, $denied->headers->has('X-Request-Id'));
        same(403, merchantRequest(merchantKey($inactive), $route)->getStatusCode());
        $live = merchantRequest(merchantKey($active), $route)->getData(true);
        same('live', $live['environment']);
        same([$ownedAccount->id], array_column($live['data'], 'id'));
        $response = merchantRequest(merchantKey($active, true), $route);
        same(200, $response->getStatusCode());
        same('sandbox', $response->getData(true)['environment']);
        same([], $response->getData(true)['data']);
    }),
    'API-02' => inTransaction(function (): void {
        $owner = merchant('phase11-api-create');
        $payment = account($owner);
        $live = merchantKey($owner);
        $sandbox = merchantKey($owner, true);
        $store = app(OrderApiController::class)->store(...);
        foreach (['0.99', '100001', '15.251'] as $amount) {
            raises(ValidationException::class, fn () => merchantRequest($live, $store,
                ['amount' => $amount, 'client_order_id' => 'fixture-invalid']));
        }
        raises(ValidationException::class, fn () => merchantRequest($sandbox, $store,
            ['amount' => '15.25', 'client_order_id' => 'fixture', 'payment_account_id' => $payment->id]));
        raises(ValidationException::class, fn () => merchantRequest($live, $store,
            ['amount' => '15.25', 'client_order_id' => 'fixture', 'redirect_url' => 'https://merchant.invalid/']));
        $created = merchantRequest($live, $store,
            ['amount' => '15.25', 'client_order_id' => 'fixture', 'payment_account_id' => $payment->id]);
        same(201, $created->getStatusCode());
        $data = $created->getData(true)['data'];
        same('15.25', $data['amount']);
        same('INR', $data['currency']);
        same(false, $data['test']);
        same(true, str_starts_with($data['upi_intent'], 'upi://pay?'));
    }),
    'API-03' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-api-lookup');
        $other = merchant('phase11-api-other');
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25', 'client_order_id' => 'fixture-client']);
        $rival = $service->create($owner, ['amount' => '21.00', 'client_order_id' => $order->order_no]);
        $live = merchantKey($owner);
        $lookup = fn (string $id) => fn (Request $request) => app(OrderApiController::class)->show($request, $id);
        same($order->order_no, merchantRequest($live, $lookup($order->order_no))->getData(true)['data']['order_id']);
        same($order->order_no, merchantRequest($live, $lookup('fixture-client'))->getData(true)['data']['order_id']);
        same($rival->order_no, merchantRequest($live, $lookup($rival->order_no))->getData(true)['data']['order_id']);
        raises(Illuminate\Database\Eloquent\ModelNotFoundException::class,
            fn () => merchantRequest(merchantKey($other), $lookup($order->order_no)));
        raises(Illuminate\Database\Eloquent\ModelNotFoundException::class,
            fn () => merchantRequest(merchantKey($owner, true), $lookup($order->order_no)));
        raises(ValidationException::class, fn () => merchantRequest($live, app(OrderApiController::class)->store(...),
            ['amount' => '15.25', 'client_order_id' => 'fixture-client']));
    }),
    'API-04' => inTransaction(function (): void {
        $owner = merchant('phase11-throttle');
        $live = merchantKey($owner);
        $sandbox = merchantKey($owner, true);
        $original = config('gateway.api_key_rate_limit');
        config(['gateway.api_key_rate_limit' => 1]);
        try {
            same(200, merchantRequest($live, app(AccountApiController::class)->index(...), [], '127.0.0.32')->getStatusCode());
            $limited = merchantRequest($live, app(OrderApiController::class)->store(...),
                ['amount' => '15.25', 'client_order_id' => 'fixture'], '127.0.0.33');
            same(429, $limited->getStatusCode());
            same('0', $limited->headers->get('X-RateLimit-Remaining'));
            same(200, merchantRequest($sandbox, app(AccountApiController::class)->index(...), [], '127.0.0.33')->getStatusCode());
        } finally {
            config(['gateway.api_key_rate_limit' => $original]);
        }
    }),
    'WH-03' => inTransaction(function (OrderService $service): void {
        [$order, $event] = sandboxEvent($service, merchant('phase11-queue'));
        $dispatcher = app(WebhookOutboxDispatcher::class);
        $queue = config('queue.default');
        config(['queue.default' => 'null', 'queue.connections.null.driver' => 'null']);
        try {
            same(false, $dispatcher->dispatchOne($event->id));
            same('queue_insert_failed', $event->refresh()->last_error);
            same(null, $event->claim_token);
            same(1, $event->dispatch_attempts);
            same(now()->addSeconds(config('webhooks.dispatch_retry_seconds'))->timestamp, $event->available_at->timestamp);
        } finally {
            config(['queue.default' => $queue]);
        }
        $event->forceFill(['available_at' => now()->subSecond()])->save();
        same(true, $dispatcher->dispatchOne($event->id));
        same('queued', $event->refresh()->status);
        same(2, $event->dispatch_attempts);
        same(true, DB::table('jobs')->exists());
        (new SendWebhook($order, $event->event, $event->event_id, 1))->handle();
        same(0, $event->refresh()->delivery_attempts);
    }),
    'WH-04' => inTransaction(function (OrderService $service): void {
        [, $event] = sandboxEvent($service, merchant('phase11-retention'));
        $payload = $event->payload;
        $event->forceFill(['status' => 'delivered', 'delivered_at' => now()->subDays(40)])->save();
        $retention = app(WebhookRetentionService::class);
        same(1, $retention->offloadDeliveredPayloads());
        same(null, $event->refresh()->payload);
        same(true, DB::table('archived_webhook_payloads')->where('event_id', $event->event_id)->exists());
        same(true, $retention->restorePayload($event->event_id));
        same($payload, $event->refresh()->payload);
        same('delivered', $event->status);
        same(false, $retention->restorePayload($event->event_id));
        same(1, $retention->offloadDeliveredPayloads());
        same(1, $retention->rollbackPayloads());
        same($payload, $event->refresh()->payload);
    }),
    'RET-01' => inTransaction(function (OrderService $service): void {
        [$blocked] = sandboxEvent($service, merchant('phase34-unresolved-outbox'));
        [$eligible, $event] = sandboxEvent($service, merchant('phase34-eligible-archive'));
        $past = now()->subDays(90);
        $event->forceFill(['status' => 'delivered', 'delivered_at' => $past])->save();
        $blocked->forceFill(['paid_at' => $past])->save();
        $eligible->forceFill(['paid_at' => $past])->save();
        $ids = [];
        foreach ([$blocked, $eligible] as $order) {
            $ids[] = DB::table('webhook_logs')->insertGetId([
                'order_id' => $order->id,
                'event' => 'order.paid',
                'url' => 'https://example.invalid/webhook',
                'payload' => '{}',
                'created_at' => $past,
                'updated_at' => $past,
            ]);
        }

        same(1, app(WebhookRetentionService::class)->pruneEligibleLogs(1));
        same(true, DB::table('webhook_logs')->where('id', $ids[0])->exists());
        same(false, DB::table('webhook_logs')->where('id', $ids[1])->exists());
        same(true, DB::table('archived_webhook_logs')->where('id', $ids[1])->exists());

        $migration = require database_path('migrations/2026_11_20_000001_create_archived_webhook_records.php');
        raises(RuntimeException::class, fn () => $migration->down());
        same(true, DB::table('archived_webhook_logs')->where('id', $ids[1])->exists());
    }),
    'RET-02' => inTransaction(function (OrderService $service): void {
        Cache::forget('webhooks:retention:log-cursor');
        [$order, $event] = sandboxEvent($service, merchant('phase3-archive-conflict'));
        $past = now()->subDays(90);
        $order->forceFill(['paid_at' => $past])->save();
        $event->forceFill(['status' => 'delivered', 'delivered_at' => $past])->save();
        $log = [
            'order_id' => $order->id,
            'event' => 'order.paid',
            'url' => 'https://example.invalid/webhook',
            'payload' => '{}',
            'created_at' => $past,
            'updated_at' => $past,
        ];
        $conflicts = [];
        for ($i = 0; $i < 2; $i++) {
            $id = DB::table('webhook_logs')->insertGetId($log);
            $conflicts[] = $id;
            DB::table('archived_webhook_logs')->insert(['id' => $id, 'url' => 'https://other.invalid/webhook'] + $log);
        }
        $eligible = DB::table('webhook_logs')->insertGetId($log);
        $retention = app(WebhookRetentionService::class);
        try {
            same(0, $retention->pruneEligibleLogs(1));
            same(0, $retention->pruneEligibleLogs(1));
            same(1, $retention->pruneEligibleLogs(1));
            same(0, $retention->pruneEligibleLogs(1));
            same(2, DB::table('webhook_logs')->whereIn('id', $conflicts)->count());
            same(2, DB::table('archived_webhook_logs')->whereIn('id', $conflicts)
                ->where('url', 'https://other.invalid/webhook')->count());
            same(false, DB::table('webhook_logs')->where('id', $eligible)->exists());
            same(1, DB::table('archived_webhook_logs')->where('id', $eligible)->count());
        } finally {
            Cache::forget('webhooks:retention:log-cursor');
        }
    }),
    'OPS-01' => inTransaction(function (): void {
        $base = storage_path('app/private/phase11-'.bin2hex(random_bytes(6)));
        if (!mkdir($base, 0700)) {
            throw new RuntimeException('Could not create temporary installer state.');
        }
        $original = config('installer');
        try {
            config([
                'installer.installed_path' => $base.'/installed',
                'installer.env_path' => $base.'/.env',
                'installer.setup_lock_path' => $base.'/lock',
            ]);
            mkdir($base.'/lock', 0700);
            $installer = app(InstallationManager::class);
            same(false, $installer->privateFileIsValid($base.'/lock'));
            raises(RuntimeException::class, fn () => $installer->withSetupLock(fn () => throw new LogicException('Unsafe lock accepted')));
            file_put_contents($base.'/installed', 'fixture marker');
            $request = Request::create('/install');
            $closed = app(RedirectIfInstalled::class)->handle($request, fn () => response('unexpected'));
            same(route('home'), $closed->getTargetUrl());
        } finally {
            config(['installer' => $original]);
        }
    }),
    'OPS-02' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase11-ops-owner');
        $payment = account($owner);
        $service->create($owner, ['amount' => '15.25', 'payment_account_id' => $payment->id]);
        raises(Illuminate\Database\QueryException::class, fn () => $payment->delete());
        same(true, PaymentAccount::whereKey($payment->id)->exists());
        $request = Request::create('/');
        $request->setUserResolver(fn () => $owner);
        same(403, raises(HttpException::class,
            fn () => app(EnsureAdmin::class)->handle($request, fn () => response('unexpected')))->getStatusCode());
    }),
    'ADMIN-01' => inTransaction(function (): void {
        $operator = merchant('phase22-operator');
        $operator->forceFill(['role' => 'admin'])->save();
        $target = merchant('phase22-target');
        $request = Request::create('/admin', 'POST');
        $request->setUserResolver(fn () => $operator);
        $controller = app(AdminController::class);

        AdminAuditLog::creating(static function (AdminAuditLog $log) use ($target): void {
            if ((int) $log->subject_id === (int) $target->id && $log->action === 'merchant_enabled') {
                throw new RuntimeException('Synthetic audit insert failure');
            }
        });

        $controller->toggleMerchant($request, $target);
        same(false, $target->fresh()->is_active);
        $audit = AdminAuditLog::where('subject_type', 'user')->where('subject_id', $target->id);
        same('merchant_disabled', $audit->sole()->action);
        same((int) $operator->id, $audit->sole()->actor_admin_id);

        $failure = raises(RuntimeException::class, fn () => $controller->toggleMerchant($request, $target));
        same('Synthetic audit insert failure', $failure->getMessage());
        same(false, $target->fresh()->is_active);
        same(1, $audit->count());
        same(403, raises(HttpException::class,
            fn () => $controller->toggleMerchant($request, $operator))->getStatusCode());
    }),
    'ADMIN-02' => inTransaction(function (OrderService $service): void {
        $owner = merchant('phase3-denial-owner');
        account($owner);
        $order = $service->create($owner, ['amount' => '15.25']);
        $operator = merchant('phase3-denial-admin');
        $operator->forceFill(['role' => 'admin'])->save();

        $request = Request::create('/admin', 'POST');
        $request->setUserResolver(fn () => $operator);
        $error = raises(HttpException::class,
            fn () => app(AdminController::class)->manualPaymentOverride($request, $order));
        same(403, $error->getStatusCode());
        same('Administrative payment override is unavailable.', $error->getMessage());
        same(Order::PENDING, $order->fresh()->status);
        same(false, WebhookOutbox::where('order_id', $order->id)->exists());
        same(false, AdminAuditLog::where('subject_type', 'order')->where('subject_id', $order->id)->exists());
    }),
    'OPS-03' => inTransaction(function (): void {
        $oldKey = random_bytes(32);
        $currentKey = random_bytes(32);
        Model::encryptUsing(new Encrypter($oldKey, 'AES-256-CBC'));
        try {
            $owner = merchant('phase11-ciphertext');
            $owner->forceFill(['api_secret' => 'synthetic-api', 'webhook_secret' => 'synthetic-webhook'])->save();
            $payment = account($owner, ['credentials' => ['mid' => 'synthetic-mid']]);
            same(false, str_contains($payment->getRawOriginal('credentials'), 'synthetic-mid'));
            same(false, str_contains($owner->getRawOriginal('api_secret'), 'synthetic-api'));
            $new = new Encrypter($currentKey, 'AES-256-CBC');
            Model::encryptUsing($new);
            raises(Illuminate\Contracts\Encryption\DecryptException::class, fn () => $payment->fresh()->credential('mid'));
            $new->previousKeys([$oldKey]);
            same('synthetic-mid', $payment->fresh()->credential('mid'));
            same('synthetic-api', $owner->fresh()->api_secret);
            same('synthetic-webhook', $owner->fresh()->webhook_secret);
        } finally {
            Model::encryptUsing(null);
        }
    }),
    'KEY-01' => inTransaction(function (): void {
        $owner = merchant('phase23-credential-check');
        $active = app('encrypter');
        $old = new Encrypter(random_bytes(32), 'AES-256-CBC');
        $ciphertext = $old->encryptString('synthetic-key-retirement-fixture');
        $row = DB::table('users')->where('id', $owner->id);

        $row->update(['sandbox_api_secret' => $ciphertext]);
        same(1, Artisan::call('credentials:verify-active-key'));
        same($ciphertext, $row->value('sandbox_api_secret'));
        same(false, str_contains(Artisan::output(), 'synthetic-key-retirement-fixture'));

        $row->update(['sandbox_api_secret' => $active->encryptString('synthetic-current')]);
        same(0, Artisan::call('credentials:verify-active-key'));

        $row->update(['sandbox_api_secret' => 'invalid-synthetic-ciphertext']);
        same(1, Artisan::call('credentials:verify-active-key'));
        same(false, str_contains(Artisan::output(), 'invalid-synthetic-ciphertext'));
    }),
];
