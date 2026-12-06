<?php

declare(strict_types=1);

use App\Http\Controllers\CheckoutController;
use App\Models\Order;
use App\Services\OrderService;
use App\Services\Verifiers\PaytmBusinessVerifier;
use App\Services\Verifiers\PaytmPgVerifier;
use App\Services\Verifiers\PhonePePgVerifier;
use App\Services\Verifiers\VerificationResult;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

function paytmPgFixture(array $credentials = []): Order
{
    return fixtureOrder('paytm_pg', $credentials + [
        'environment' => 'production', 'mid' => 'FIXTUREMID', 'merchant_key' => FIXTURE_PAYTM_KEY,
    ]);
}

return [
    'PB-03' => function (): void {
        config([
            'gateway.provider_timezone' => 'Asia/Kolkata', 'gateway.evidence_require_timestamp' => true,
            'gateway.paytm_status_url' => 'https://business.invalid/status',
        ]);
        $at = now()->subMinute();
        $year = $at->copy()->setTimezone('Asia/Kolkata')->format('Y-m-d H:i:s');
        foreach ([
            ['TXNDATE' => $at->toIso8601String(), 'TXNDATETIME' => 'invalid'],
            ['TXNDATETIME' => (string) $at->timestamp],
            ['txnDate' => (string) $at->getTimestampMs()],
            ['txnDate' => $year],
        ] as $raw) {
            $parsed = VerificationResult::extractRawTimestamp('paytm_business', $raw);
            same($at->timestamp, $parsed?->timestamp, 'Paytm Business timestamp alias or format');
        }
        foreach ([[], ['TXNDATE' => 'not-a-date'], ['TXNDATE' => 'not-a-date', 'txnDate' => $year]] as $raw) {
            fakeHttp(['https://business.invalid/status*' => Http::response($raw + [
                'STATUS' => 'TXN_SUCCESS', 'ORDERID' => FIXTURE_ORDER, 'TXNAMOUNT' => '15.25',
                'BANKTXNID' => '000000000012',
            ])]);
            $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
            same(false, (new PaytmBusinessVerifier)->check($order)->paid);
        }
    },
    'PB-05' => function (): void {
        $verifier = new PaytmBusinessVerifier;
        fakeHttp([]);
        $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
        $order->user_id = 432;
        raises(ValidationException::class, fn () => $verifier->check($order));
        $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
        $order->environment = Order::SANDBOX;
        raises(ValidationException::class, fn () => $verifier->check($order));
        raises(ValidationException::class, fn () => $verifier->check(fixtureOrder('manual')));
        Http::assertNothingSent();
        config(['gateway.paytm_status_url' => 'https://business.invalid/status']);
        fakeHttp(['https://business.invalid/status*' => Http::response(['STATUS' => 'PENDING'])]);
        $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
        parse_str((string) parse_url($order->upiIntentUrl(), PHP_URL_QUERY), $intent);
        same(false, $verifier->check($order)->paid);
        parse_str((string) parse_url(requestAt()->url(), PHP_URL_QUERY), $query);
        same($intent['tr'], json_decode($query['JsonData'], true, flags: JSON_THROW_ON_ERROR)['ORDERID']);
    },
    'PT-04' => function (): void {
        config(['gateway.paytm_pg.production' => 'https://paytm.invalid']);
        $order = paytmPgFixture();
        $adapter = new PaytmPgVerifier;
        fakeHttp([
            'https://paytm.invalid/theia/api/v1/initiateTransaction*' => Http::response([
                'body' => ['resultInfo' => ['resultStatus' => 'S']],
            ]),
        ]);
        raises(RuntimeException::class, fn () => $adapter->startCheckout($order, 'https://merchant.invalid/return'));
        Http::assertSentCount(1);
        same(null, $order->provider_checkout);
        fakeHttp(['https://paytm.invalid/v3/order/status' => Http::failedConnection('Synthetic timeout')]);
        same(false, $adapter->check($order)->paid);
        same(Order::PENDING, $order->status);
    },
    'PT-05' => function (): void {
        config(['gateway.paytm_pg.production' => 'https://paytm.invalid']);
        $adapter = new PaytmPgVerifier;
        fakeHttp([]);
        $foreign = paytmPgFixture();
        $foreign->user_id = 432;
        raises(ValidationException::class, fn () => $adapter->check($foreign));
        $sandbox = paytmPgFixture(['environment' => 'sandbox']);
        raises(ValidationException::class, fn () => $adapter->startCheckout($sandbox, 'https://merchant.invalid/return'));
        raises(ValidationException::class, fn () => $adapter->check(fixtureOrder('manual')));
        Http::assertNothingSent();
        fakeHttp(['https://paytm.invalid/v3/order/status' => Http::response(['body' => []])]);
        same(false, $adapter->check(paytmPgFixture(['mid' => 'SYNTHETICMID']))->paid);
        same('SYNTHETICMID', requestAt()->data()['body']['mid']);
        assertCallbackChecksStatus(paytmPgFixture());
    },
    'PH-04' => function (): void {
        phonepeConfig();
        Cache::store('array')->flush();
        fakeHttp(['https://phonepe.invalid/token' => Http::response([], 403)]);
        $adapter = new PhonePePgVerifier;
        same(false, $adapter->check(phonepeOrder())->paid);
        Http::assertSentCount(1);
        fakeHttp([
            'https://phonepe.invalid/token' => Http::sequence()->push(['access_token' => 'first'])->push(['access_token' => 'second']),
            'https://phonepe.invalid/checkout/v2/order/*' => Http::sequence()->push([], 401)->push([], 401),
        ]);
        same(false, $adapter->check(phonepeOrder())->paid);
        Http::assertSentCount(4);
        fakeHttp(['https://phonepe.invalid/checkout/v2/order/*' => Http::failedConnection('Synthetic timeout')]);
        same(false, $adapter->check(phonepeOrder())->paid);
    },
    'PH-05' => function (): void {
        phonepeConfig();
        fakeHttp([]);
        $order = phonepeOrder();
        $order->paymentAccount->credentials = ['environment' => 'sandbox'];
        $adapter = new PhonePePgVerifier;
        raises(ValidationException::class, fn () => $adapter->check($order));
        $order = phonepeOrder();
        $order->environment = Order::SANDBOX;
        raises(ValidationException::class, fn () => $adapter->startCheckout($order, 'https://merchant.invalid/return'));
        Http::assertNothingSent();
        assertCallbackChecksStatus(phonepeOrder());
    },
];

function assertCallbackChecksStatus(Order $order): void
{
    $spy = new class extends OrderService {
        public array $calls = [];

        public function __construct() {}

        public function check(Order $order, bool $force = false): Order
        {
            $this->calls[] = [$order->order_no, $force];
            return $order;
        }
    };
    $result = (new CheckoutController($spy))->return($order);
    same([[FIXTURE_ORDER, true]], $spy->calls);
    same(route('pay.show', $order), $result->getTargetUrl());
    same(Order::PENDING, $order->status);
}
