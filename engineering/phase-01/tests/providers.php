<?php

use App\Http\Controllers\CheckoutController;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Services\Verifiers\ManualVerifier;
use App\Services\Verifiers\PaytmBusinessVerifier;
use App\Services\Verifiers\PaytmPgVerifier;
use App\Services\Verifiers\PhonePePgVerifier;
use App\Support\PaytmChecksum;
use App\Support\WebhookSignature;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

const FIXTURE_ORDER = 'FIXTURE_ORDER_01';
const FIXTURE_PAYTM_KEY = 'synthetic-key-01';

function fixtureOrder(string $provider, array $credentials = []): Order
{
    $account = new PaymentAccount;
    $account->forceFill([
        'id' => 12, 'user_id' => 23, 'provider' => $provider, 'credentials' => $credentials,
        'upi_id' => 'fixture@invalid', 'payee_name' => 'Synthetic & Co',
    ]);
    $order = new class extends Order {
        public function load($relations)
        {
            if ($relations !== 'paymentAccount' || !$this->relationLoaded('paymentAccount')) {
                throw new LogicException('Only the synthetic preloaded relation is available.');
            }

            return $this;
        }
    };
    $order->forceFill([
        'id' => 31, 'user_id' => 23, 'payment_account_id' => 12, 'environment' => Order::LIVE,
        'status' => Order::PENDING, 'order_no' => FIXTURE_ORDER, 'client_order_id' => 'fixture-client',
        'amount' => '15.25', 'note' => 'Synthetic & test', 'expires_at' => now()->addMinutes(15),
    ]);

    return $order->setRelation('paymentAccount', $account);
}

function fakeHttp(array $routes): void
{
    Http::swap(new class extends Factory {
        protected function newPendingRequest()
        {
            return parent::newPendingRequest()->setHandler(static function (): never {
                throw new LogicException('Unexpected request reached the disabled transport.');
            });
        }
    });
    Http::preventStrayRequests();
    Http::fake($routes);
}

function requestAt(int $index = 0): Request
{
    return Http::recorded()[$index][0];
}

return [
    'PB-01' => function (): void {
        config(['gateway.paytm_status_url' => 'https://business.invalid/status']);
        fakeHttp(['https://business.invalid/status*' => Http::response(['STATUS' => 'PENDING'])]);
        $verifier = new PaytmBusinessVerifier;
        same(false, $verifier->check(fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']))->paid);
        Http::assertSentCount(1);
        $request = requestAt();
        same('GET', $request->method());
        parse_str(parse_url($request->url(), PHP_URL_QUERY), $query);
        same(['JsonData' => '{"MID":"FIXTUREMID","ORDERID":"FIXTURE_ORDER_01"}'], $query);
        same(true, $request->hasHeader('Accept', 'application/json'));
        same(false, $request->hasHeader('Authorization'));

        fakeHttp([]);
        same(false, $verifier->check(fixtureOrder('paytm_business'))->paid);
        config(['gateway.enable_paytm_business' => false]);
        try {
            same(false, $verifier->check(fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']))->paid);
            Http::assertNothingSent();
        } finally {
            config(['gateway.enable_paytm_business' => true]);
        }
    },
    'PB-02' => function (): void {
        $body = [
            'STATUS' => 'TXN_SUCCESS', 'ORDERID' => FIXTURE_ORDER, 'TXNAMOUNT' => '15.25',
            'BANKTXNID' => '000000000012', 'TXNID' => 'fixture-txn', 'TXNDATE' => '2026-01-02T03:03:05Z',
            'MID' => 'FIXTUREMID',
        ];
        $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
        $verifier = new PaytmBusinessVerifier;
        $verify = static function (array $response) use ($order, $verifier) {
            fakeHttp(['https://business.invalid/status*' => Http::response($response)]);
            return $verifier->check($order);
        };
        config(['gateway.paytm_status_url' => 'https://business.invalid/status']);
        $evidence = $verify($body);
        same(true, $evidence->paid);
        same('15.25', $evidence->amount);
        same('INR', $evidence->currency);
        same('fixture-txn', $evidence->txnId);
        same(12, $evidence->paymentAccountId);
        same(false, array_key_exists('MID', $evidence->raw));
        foreach ([
            ['ORDERID' => 'DIFFERENT'], ['TXNAMOUNT' => '15.251'], ['CURRENCY' => 'USD'],
            ['TXNID' => '', 'BANKTXNID' => ''], ['STATUS' => 'PENDING'], ['TXNDATE' => 'invalid'],
        ] as $change) {
            same(false, $verify(array_replace($body, $change))->paid, 'Mismatched evidence was accepted');
        }
    },
    'PB-04' => function (): void {
        config(['gateway.paytm_status_url' => 'https://business.invalid/status']);
        $order = fixtureOrder('paytm_business', ['mid' => 'FIXTUREMID']);
        $verifier = new PaytmBusinessVerifier;
        fakeHttp(['https://business.invalid/status*' => Http::failedConnection('Connection timed out')]);
        $result = $verifier->check($order);
        same(false, $result->paid);
        same('timeout', $result->raw['code']);
        fakeHttp(['https://business.invalid/status*' => Http::response('not json', 502)]);
        same(false, $verifier->check($order)->paid);
    },
    'PT-01' => function (): void {
        config(['gateway.paytm_pg.production' => 'https://paytm.invalid']);
        fakeHttp([
            'https://paytm.invalid/theia/api/v1/initiateTransaction*' => Http::response([
                'body' => ['resultInfo' => ['resultStatus' => 'S'], 'txnToken' => 'synthetic-token'],
            ]),
        ]);
        $order = fixtureOrder('paytm_pg', [
            'environment' => 'production', 'mid' => 'FIXTUREMID', 'merchant_key' => FIXTURE_PAYTM_KEY,
        ]);
        $checkout = (new PaytmPgVerifier)->startCheckout($order, 'https://merchant.invalid/return');
        $request = requestAt();
        same('POST', $request->method());
        same('https://paytm.invalid/theia/api/v1/initiateTransaction?mid=FIXTUREMID&orderId='.FIXTURE_ORDER, $request->url());
        $envelope = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        same([
            'requestType' => 'Payment', 'mid' => 'FIXTUREMID', 'websiteName' => 'DEFAULT',
            'orderId' => FIXTURE_ORDER, 'callbackUrl' => 'https://merchant.invalid/return',
            'txnAmount' => ['value' => '15.25', 'currency' => 'INR'], 'userInfo' => ['custId' => 'CUST23X31'],
        ], $envelope['body']);
        same('form', $checkout['type']);
        same('https://paytm.invalid/theia/api/v1/showPaymentPage?mid=FIXTUREMID&orderId='.FIXTURE_ORDER, $checkout['url']);
        same(['mid' => 'FIXTUREMID', 'orderId' => FIXTURE_ORDER, 'txnToken' => 'synthetic-token'], $checkout['fields']);
        same(now()->addMinutes(14)->timestamp, $checkout['expires_at']);
    },
    'PT-02' => function (): void {
        $body = '{"callbackUrl":"https://merchant.invalid/return","txnAmount":{"value":"15.25","currency":"INR"}}';
        $signature = PaytmChecksum::generate($body, FIXTURE_PAYTM_KEY);
        $plain = openssl_decrypt($signature, 'AES-128-CBC', FIXTURE_PAYTM_KEY, 0, '@@@@&&&&####$$$$');
        same(true, is_string($plain));
        $salt = substr($plain, -4);
        same(hash('sha256', $body.'|'.$salt).$salt, $plain);
        same(true, PaytmChecksum::verify($body, FIXTURE_PAYTM_KEY, $signature));
        same(false, PaytmChecksum::verify($body.' ', FIXTURE_PAYTM_KEY, $signature));
    },
    'PT-03' => function (): void {
        config(['gateway.paytm_pg.production' => 'https://paytm.invalid']);
        $order = fixtureOrder('paytm_pg', [
            'environment' => 'production', 'mid' => 'FIXTUREMID', 'merchant_key' => FIXTURE_PAYTM_KEY,
        ]);
        $body = [
            'resultInfo' => ['resultStatus' => 'TXN_SUCCESS'], 'orderId' => FIXTURE_ORDER,
            'txnAmount' => '15.25', 'currency' => 'INR', 'bankTxnId' => '000000000012',
            'txnId' => 'synthetic-txn', 'txnDate' => '2026-01-02T03:03:05Z',
        ];
        $verify = static function (array $payload) use ($order) {
            fakeHttp(['https://paytm.invalid/v3/order/status' => Http::response(['body' => $payload])]);
            return (new PaytmPgVerifier)->check($order);
        };
        same(true, $verify($body)->paid);
        $request = requestAt();
        $payload = json_decode($request->body(), true, flags: JSON_THROW_ON_ERROR);
        $wireBody = '{"mid":"FIXTUREMID","orderId":"FIXTURE_ORDER_01"}';
        same(true, str_starts_with($request->body(), '{"body":'.$wireBody.',"head":'));
        same(true, $request->hasHeader('Content-Type', 'application/json'));
        same(true, PaytmChecksum::verify($wireBody, FIXTURE_PAYTM_KEY, $payload['head']['signature']));
        foreach ([
            ['txnAmount' => '15.26'], ['orderId' => 'OTHER'], ['currency' => 'USD'],
            ['bankTxnId' => '', 'txnId' => ''], ['txnDate' => 'invalid'],
        ] as $change) {
            same(false, $verify(array_replace($body, $change))->paid);
        }
    },
    'PH-01' => function (): void {
        phonepeConfig();
        Cache::store('array')->flush();
        fakeHttp([
            'https://phonepe.invalid/token' => Http::sequence()->push(['access_token' => 'first'])->push(['access_token' => 'second']),
            'https://phonepe.invalid/checkout/v2/order/*' => Http::sequence()->push([], 401)->push(['state' => 'PENDING'])->push(['state' => 'PENDING']),
        ]);
        $verifier = new PhonePePgVerifier;
        $order = phonepeOrder();
        same(false, $verifier->check($order)->paid);
        same(false, $verifier->check($order)->paid);
        Http::assertSentCount(5);
        same('POST', requestAt()->method());
        same(true, requestAt()->hasHeader('Content-Type', 'application/x-www-form-urlencoded'));
        parse_str(requestAt()->body(), $form);
        same(['client_id' => 'fixture-client', 'client_version' => '1', 'client_secret' => 'synthetic-secret', 'grant_type' => 'client_credentials'], $form);
        same(true, requestAt(1)->hasHeader('Authorization', 'O-Bearer first'));
        same(true, requestAt(3)->hasHeader('Authorization', 'O-Bearer second'));
        same(true, requestAt(4)->hasHeader('Authorization', 'O-Bearer second'));
    },
    'PH-02' => function (): void {
        phonepeConfig();
        Cache::store('array')->flush();
        fakeHttp([
            'https://phonepe.invalid/token' => Http::response(['access_token' => 'fixture-token']),
            'https://phonepe.invalid/checkout/v2/pay' => Http::response([
                'redirectUrl' => 'https://phonepe.invalid/synthetic-redirect',
                'expireAt' => now()->addMinutes(16)->timestamp * 1000,
            ]),
        ]);
        $order = phonepeOrder();
        $checkout = (new PhonePePgVerifier)->startCheckout($order, 'https://merchant.invalid/return');
        same('POST', requestAt(1)->method());
        same([
            'merchantOrderId' => FIXTURE_ORDER, 'amount' => 1525, 'expireAfter' => 900,
            'paymentFlow' => [
                'type' => 'PG_CHECKOUT', 'message' => 'Synthetic & test',
                'merchantUrls' => ['redirectUrl' => 'https://merchant.invalid/return'],
            ],
            'metaInfo' => ['udf1' => 'fixture-client'],
        ], requestAt(1)->data());
        same([
            'type' => 'redirect', 'url' => 'https://phonepe.invalid/synthetic-redirect',
            'expires_at' => now()->addMinutes(16)->timestamp,
        ], $checkout);
    },
    'PH-03' => function (): void {
        phonepeConfig();
        Cache::store('array')->flush();
        $body = [
            'state' => 'COMPLETED', 'merchantOrderId' => FIXTURE_ORDER, 'amount' => 1525, 'orderId' => 'fixture-provider-order',
            'paymentDetails' => [
                ['state' => 'FAILED', 'transactionId' => 'failed-do-not-use'],
                ['state' => 'COMPLETED', 'transactionId' => 'fixture-paid', 'rail' => ['utr' => '000000000012'],
                    'completedAt' => now()->subMinute()->getTimestampMs()],
            ],
        ];
        $verify = static function (array $response) {
            fakeHttp([
                'https://phonepe.invalid/token' => Http::response(['access_token' => 'fixture-token']),
                'https://phonepe.invalid/checkout/v2/order/*' => Http::response($response),
            ]);
            return (new PhonePePgVerifier)->check(phonepeOrder());
        };
        $paid = $verify($body);
        same(true, $paid->paid);
        same('fixture-paid', $paid->txnId);
        same('000000000012', $paid->utr);
        same(now()->subMinute()->timestamp, $paid->occurredAt->timestamp);
        $requests = Http::recorded();
        same('GET', $requests->last()[0]->method());
        same('https://phonepe.invalid/checkout/v2/order/'.FIXTURE_ORDER.'/status?details=false', $requests->last()[0]->url());
        foreach ([['amount' => 1526], ['merchantOrderId' => 'OTHER'], ['currency' => 'USD'], ['state' => 'FAILED']] as $change) {
            same(false, $verify(array_replace($body, $change))->paid);
        }
    },
    'QR-01' => function (): void {
        $controller = app(CheckoutController::class);
        $qr = $controller->qr(fixtureOrder('manual'));
        same(200, $qr->getStatusCode());
        same('image/svg+xml', $qr->headers->get('Content-Type'));
        same('600', (string) $qr->headers->getCacheControlDirective('max-age'));
        same(true, $qr->headers->hasCacheControlDirective('private'));
        $svg = simplexml_load_string($qr->getContent());
        same('svg', $svg->getName());
        same('320', (string) $svg['width']);
        same('320', (string) $svg['height']);
        same(false, $qr->getContent() === $controller->qr(fixtureOrder('paytm_business'))->getContent());
        $expired = fixtureOrder('manual');
        $expired->status = Order::EXPIRED;
        same(404, raises(Symfony\Component\HttpKernel\Exception\HttpException::class,
            fn () => $controller->qr($expired))->getStatusCode());
    },
    'QR-02' => function (): void {
        $manual = fixtureOrder('manual');
        $direct = fixtureOrder('paytm_business');
        same('upi://pay?pa=fixture%40invalid&pn=Synthetic%20%26%20Co&am=15.25&cu=INR&tn=Synthetic%20%26%20test', $manual->upiIntentUrl());
        same('phonepe://pay?pa=fixture%40invalid&pn=Synthetic%20%26%20Co&am=15.25&cu=INR&tr='.FIXTURE_ORDER.'&tn=Synthetic%20%26%20test', $direct->upiIntentUrl('phonepe://pay'));
        $manual->note = null;
        same(true, str_ends_with($manual->upiIntentUrl(), '&tn='.FIXTURE_ORDER));
    },
    'MU-04' => function (): void {
        fakeHttp([]);
        $order = fixtureOrder('manual');
        same(false, (new ManualVerifier)->check($order)->paid);
        same(false, str_contains($order->upiIntentUrl(), '&tr='));
        same(true, $order->acceptsCustomerUtr());
        $order->utr_attempts = Order::MAX_UTR_ATTEMPTS;
        same(false, $order->acceptsCustomerUtr());
        Http::assertNothingSent();
    },
    'WH-02' => function (): void {
        $body = '{"event":"order.paid","data":{"test":true}}';
        $timestamp = 1767323045;
        $secret = 'synthetic-signing-key';
        $signature = WebhookSignature::sign($body, $secret, $timestamp);
        $expected = hash_hmac('sha256', $timestamp.'.'.$body, $secret);
        same("t={$timestamp},v1={$expected}", $signature['header']);
        same(true, WebhookSignature::verify($body, $signature['header'], $secret, 300, $timestamp + 300));
        same(false, WebhookSignature::verify($body, $signature['header'], $secret, 300, $timestamp + 301));
        same(false, WebhookSignature::verify($body.' ', $signature['header'], $secret, 300, $timestamp));
    },
];

function phonepeConfig(): void
{
    config([
        'cache.default' => 'array',
        'gateway.phonepe_pg.production' => [
            'token_url' => 'https://phonepe.invalid/token', 'base_url' => 'https://phonepe.invalid',
        ],
    ]);
}

function phonepeOrder(): Order
{
    return fixtureOrder('phonepe_pg', [
        'environment' => 'production', 'client_id' => 'fixture-client',
        'client_secret' => 'synthetic-secret', 'client_version' => '1',
    ]);
}
