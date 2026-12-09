<?php

declare(strict_types=1);

use App\Http\Controllers\Api\OrderApiController;
use App\Jobs\SendWebhook;
use App\Models\Order;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\Verifiers\VerificationResult;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;

return [
    'FIN-01' => inTransaction(function (OrderService $service): void {
        $merchantA = merchant('recon-a');
        $merchantB = merchant('recon-b');
        $accountA = account($merchantA, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'SYNTHETIC-MID-SECRET'], 'daily_limit' => null]);
        $manualA = account($merchantA, ['provider' => 'manual', 'daily_limit' => null]);
        account($merchantB, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'SYNTHETIC-MID-B'], 'daily_limit' => null]);

        // 1. Pending order (past expiry)
        $pending = $service->create($merchantA, ['amount' => '10.00', 'client_order_id' => 'fin-pend-1']);
        Order::whereKey($pending->id)->update(['expires_at' => now()->subMinute()]);

        // 2. Expired within late grace & expired past late grace
        $expGrace = $service->create($merchantA, ['amount' => '20.00', 'client_order_id' => 'fin-exp-grace']);
        Order::whereKey($expGrace->id)->update([
            'status' => Order::EXPIRED,
            'expires_at' => now()->subHours(2),
            'original_expires_at' => now()->subHours(2),
        ]);
        $expOld = $service->create($merchantA, ['amount' => '21.00', 'client_order_id' => 'fin-exp-old']);
        Order::whereKey($expOld->id)->update([
            'status' => Order::EXPIRED,
            'expires_at' => now()->subHours(48),
            'original_expires_at' => now()->subHours(48),
        ]);

        // 3. Conclusive automated late provider recovery vs non-provider admin override after expiry
        $paidA = $service->create($merchantA, ['amount' => '30.00', 'client_order_id' => 'fin-paid-a']);
        $paidB = $service->create($merchantB, ['amount' => '30.00', 'client_order_id' => 'fin-paid-b']);
        Order::whereKey($paidA->id)->update([
            'status' => Order::PAID, 'utr' => '999000111222', 'provider_txn_id' => 'PTM-DUP-001',
            'verified_by' => 'provider', 'paid_at' => now()->addMinute(),
            'original_expires_at' => now()->subMinute(),
        ]);
        Order::whereKey($paidB->id)->update([
            'status' => Order::PAID, 'utr' => '999000111222', 'provider_txn_id' => 'PTM-DUP-001',
            'verified_by' => 'provider', 'paid_at' => now(),
        ]);

        $overrideLate = $service->create($merchantA, ['amount' => '32.00', 'client_order_id' => 'fin-override-late']);
        Order::whereKey($overrideLate->id)->update([
            'status' => Order::PAID, 'utr' => '888777666555', 'provider_txn_id' => 'OVR-LATE-01',
            'verified_by' => 'admin_override', 'paid_at' => now()->addMinutes(5),
            'original_expires_at' => now()->subMinutes(5),
        ]);

        // 4. Review order on merchantA whose customer_utr collides with merchantB's paid order utr
        $paidB2 = $service->create($merchantB, ['amount' => '31.00', 'client_order_id' => 'fin-paid-b2']);
        Order::whereKey($paidB2->id)->update([
            'status' => Order::PAID, 'utr' => '999000111333', 'provider_txn_id' => 'PTM-DUP-002',
            'verified_by' => 'provider', 'paid_at' => now(),
        ]);
        $review = $service->create($merchantA, ['amount' => '30.00', 'client_order_id' => 'fin-review-1', 'payment_account_id' => $manualA->id]);
        $service->submitCustomerUtr($review, '999000111333');

        // 5. Paid order missing evidence & outbox
        $paidMissing = $service->create($merchantA, ['amount' => '40.00', 'client_order_id' => 'fin-missing-ev']);
        Order::whereKey($paidMissing->id)->update(['status' => Order::PAID, 'paid_at' => now(), 'verified_by' => null]);

        // 6. Allocation discrepancy (sandbox order with non-null payment_account_id forced in DB)
        $sbDiscrep = $service->create($merchantA, ['amount' => '50.00', 'client_order_id' => 'fin-sb-disc'], Order::SANDBOX);
        Order::whereKey($sbDiscrep->id)->update(['payment_account_id' => $accountA->id]);

        // 7. Due/failed webhook outbox gap
        [, $dueEvent] = sandboxEvent($service, $merchantA);
        $dueEvent->forceFill(['status' => 'failed', 'last_error' => 'http_503', 'available_at' => now()->subMinute()])->save();

        $beforeOrders = DB::table('orders')->orderBy('id')->get()->toJson();
        $beforeOutbox = DB::table('webhook_outbox')->orderBy('id')->get()->toJson();

        $exit = Artisan::call('orders:reconcile-report', ['--json' => true]);
        $output = Artisan::output();
        same(0, $exit, $output);
        $report = json_decode($output, true, 512, JSON_THROW_ON_ERROR);

        same(true, $report['read_only'], 'read_only');
        same(true, $report['privacy']['sensitive_identifiers_masked'], 'masked by default');
        same(false, $report['privacy']['sensitive_identifiers_included'], 'sensitive excluded by default');
        same(true, $report['privacy']['raw_errors_redacted'], 'raw_errors_redacted');
        same(false, $report['snapshot_consistency']['atomic_snapshot'], 'atomic_snapshot note');
        same(2, $report['pending_orders']['total_matching'], 'pending_orders');
        same(true, $report['pending_orders']['items'][0]['past_expiry'], 'past_expiry');
        same(2, $report['expired_orders']['total_matching'], 'expired_orders');
        same(1, $report['post_expiry_paid_orders']['conclusive_late_payment_recoveries']['total_matching'], 'conclusive_late_payment_recoveries');
        same('conclusive_late_provider_verification', $report['post_expiry_paid_orders']['conclusive_late_payment_recoveries']['items'][0]['classification']);
        same(1, $report['post_expiry_paid_orders']['other_paid_after_original_expiry']['total_matching'], 'other_paid_after_original_expiry');
        same('admin_override_after_expiry', $report['post_expiry_paid_orders']['other_paid_after_original_expiry']['items'][0]['classification']);
        same(1, $report['conflicting_references']['potential_utr_collisions']['total_matching'], 'potential_utr_collisions');
        same('potential_collision', $report['conflicting_references']['potential_utr_collisions']['items'][0]['classification']);
        same(false, $report['conflicting_references']['potential_utr_collisions']['items'][0]['confirmed_duplicate_credit']);
        same(1, $report['conflicting_references']['potential_provider_txn_collisions']['total_matching'], 'potential_provider_txn_collisions');
        same(1, $report['conflicting_references']['review_customer_utr_matching_paid']['total_matching'], 'review_customer_utr_matching_paid');
        same(1, $report['unmatched_evidence']['paid_missing_evidence']['total_matching'], 'paid_missing_evidence');
        same(1, $report['unmatched_evidence']['allocation_discrepancies']['total_matching'], 'allocation_discrepancies');
        same(true, $report['unmatched_evidence']['allocation_discrepancies']['items'][0]['unexpected_sandbox_account']);
        same(true, $report['webhook_delivery_gaps']['paid_orders_missing_outbox']['total_matching'] >= 4, 'paid_orders_missing_outbox');
        same(2, $report['webhook_delivery_gaps']['unresolved_or_due_outbox']['total_matching'], 'unresolved_or_due_outbox');
        same('http_5xx', $report['webhook_delivery_gaps']['unresolved_or_due_outbox']['items'][1]['error_category']);

        // Default report must not emit unmasked references, internal PKs, or credentials.
        same(false, str_contains($output, 'SYNTHETIC-MID-SECRET'), 'secret leakage');
        same(false, str_contains($output, '999000111222'), 'raw UTR leaked in default mode');
        same(false, str_contains($output, 'PTM-DUP-001'), 'raw provider_txn_id leaked in default mode');
        same(false, str_contains($output, $paidA->order_no), 'raw order_no leaked in default mode');
        same(false, str_contains($output, $dueEvent->event_id), 'raw event_id leaked in default mode');
        same(false, array_key_exists('payment_account_id', $report['unmatched_evidence']['allocation_discrepancies']['items'][0]), 'no internal payment_account_id');
        same($beforeOrders, DB::table('orders')->orderBy('id')->get()->toJson(), 'orders mutated');
        same($beforeOutbox, DB::table('webhook_outbox')->orderBy('id')->get()->toJson(), 'outbox mutated');
        Http::assertNothingSent();
    }),

    'FIN-02' => inTransaction(function (OrderService $service): void {
        $owner = merchant('fin-precision');
        account($owner, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'SYNTH-MID-01'], 'daily_limit' => null]);
        $api = app(OrderApiController::class);

        foreach (['0.99', '12.345', '100000.01', '-5.00'] as $idx => $badAmount) {
            $req = Request::create('/api/v1/orders', 'POST', [
                'amount' => $badAmount,
                'client_order_id' => 'bad-prec-'.$idx,
            ]);
            $req->setUserResolver(fn () => $owner);
            $req->attributes->set('payment_environment', Order::LIVE);
            raises(ValidationException::class, fn () => $api->store($req));
        }

        foreach (['1.00', '12.34', '100000.00'] as $idx => $goodAmount) {
            $req = Request::create('/api/v1/orders', 'POST', [
                'amount' => $goodAmount,
                'client_order_id' => 'ok-prec-'.$idx,
            ]);
            $req->setUserResolver(fn () => $owner);
            $req->attributes->set('payment_environment', Order::LIVE);
            $res = $api->store($req);
            same(201, $res->getStatusCode());
            same($goodAmount, $res->getData(true)['data']['amount']);
        }

        $order = $service->create($owner, ['amount' => '12.34', 'client_order_id' => 'ok-mismatch']);
        $lease = setFixtureLease($order);
        $mismatch = VerificationResult::fromPaytmBusiness(
            order: $order,
            amount: '12.35',
            utr: '444555666777',
            txnId: 'TXN-MISMATCH',
            occurredAt: CarbonImmutable::now(),
        );
        raises(ValidationException::class, fn () => $service->markPaid($order, $mismatch, $lease));
        same(Order::PENDING, $order->fresh()->status);
    }),

    'FIN-03' => inTransaction(function (OrderService $service): void {
        $merchantA = merchant('fin-iso-a');
        $merchantB = merchant('fin-iso-b');
        $accA = account($merchantA, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'MID-ISO-A']]);
        $accB = account($merchantB, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'MID-ISO-B']]);

        $orderA1 = $service->create($merchantA, ['amount' => '55.00', 'client_order_id' => 'iso-a1']);
        $orderA2 = $service->create($merchantA, ['amount' => '55.00', 'client_order_id' => 'iso-a2']);
        $orderB1 = $service->create($merchantB, ['amount' => '55.00', 'client_order_id' => 'iso-b1']);

        $leaseA1 = setFixtureLease($orderA1);
        $okA1 = VerificationResult::fromPaytmBusiness(
            order: $orderA1,
            amount: '55.00',
            utr: '777888999000',
            txnId: 'TXN-ISO-1',
            occurredAt: CarbonImmutable::now(),
        );
        $service->markPaid($orderA1, $okA1, $leaseA1);
        same(Order::PAID, $orderA1->fresh()->status);

        $leaseA2 = setFixtureLease($orderA2);
        $dupA2 = VerificationResult::fromPaytmBusiness(
            order: $orderA2,
            amount: '55.00',
            utr: '777888999000',
            txnId: 'TXN-ISO-2',
            occurredAt: CarbonImmutable::now(),
        );
        raises(ValidationException::class, fn () => $service->markPaid($orderA2, $dupA2, $leaseA2));
        same(Order::PENDING, $orderA2->fresh()->status);

        $wrongAccountOrder = $service->create($merchantA, ['amount' => '55.00', 'client_order_id' => 'iso-a3']);
        $leaseWrong = setFixtureLease($wrongAccountOrder);
        $wrongResult = VerificationResult::fromPaytmBusiness(
            order: (clone $wrongAccountOrder)->setRelation('paymentAccount', $accB),
            amount: '55.00',
            utr: '777888999111',
            txnId: 'TXN-ISO-3',
            occurredAt: CarbonImmutable::now(),
        );
        raises(ValidationException::class, fn () => $service->markPaid($wrongAccountOrder, $wrongResult, $leaseWrong));

        $sb = $service->create($merchantA, ['amount' => '55.00', 'client_order_id' => 'iso-sb'], Order::SANDBOX);
        $leaseSb = setFixtureLease($sb);
        $fakeSb = VerificationResult::fromPaytmBusiness(
            order: (clone $sb)->setRelation('paymentAccount', $accA),
            amount: '55.00',
            utr: '777888999222',
            txnId: 'TXN-ISO-4',
            occurredAt: CarbonImmutable::now(),
        );
        raises(ValidationException::class, fn () => $service->markPaid($sb, $fakeSb, $leaseSb));
        same(Order::PENDING, $sb->fresh()->status);

        $leaseB1 = setFixtureLease($orderB1);
        $okB1 = VerificationResult::fromPaytmBusiness(
            order: $orderB1,
            amount: '55.00',
            utr: '777888999333',
            txnId: 'TXN-ISO-5',
            occurredAt: CarbonImmutable::now(),
        );
        $service->markPaid($orderB1, $okB1, $leaseB1);
        same(Order::PAID, $orderB1->fresh()->status);
    }),

    'FIN-04' => inTransaction(function (OrderService $service): void {
        $owner = merchant('fin-lease');
        account($owner, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'MID-LEASE']]);
        $order = $service->create($owner, ['amount' => '75.00', 'client_order_id' => 'lease-fence']);
        $staleLease = setFixtureLease($order);

        Order::whereKey($order->id)->update([
            'verification_token' => 'newer-lease-token',
            'verification_generation' => $staleLease->generation + 1,
        ]);

        $evidence = VerificationResult::fromPaytmBusiness(
            order: $order->fresh()->load('paymentAccount'),
            amount: '75.00',
            utr: '111222333444',
            txnId: 'TXN-LEASE-1',
            occurredAt: CarbonImmutable::now(),
        );
        $service->markPaid($order, $evidence, $staleLease);
        same(Order::PENDING, $order->fresh()->status);
        same(0, DB::table('webhook_outbox')->where('order_id', $order->id)->count());

        $expired = $service->create($owner, ['amount' => '80.00', 'client_order_id' => 'late-grace-end']);
        $expiredDeadline = now()->subHours(26);
        Order::whereKey($expired->id)->update([
            'status' => Order::EXPIRED,
            'expires_at' => $expiredDeadline,
            'original_expires_at' => $expiredDeadline,
        ]);
        $expired = $expired->fresh()->load('paymentAccount');
        $leaseExp = setFixtureLease($expired);
        $lateEvidence = VerificationResult::fromPaytmBusiness(
            order: $expired,
            amount: '80.00',
            utr: '111222333555',
            txnId: 'TXN-LATE-1',
            occurredAt: CarbonImmutable::now(),
        );
        raises(ValidationException::class, fn () => $service->markPaid($expired, $lateEvidence, $leaseExp));
        same(Order::EXPIRED, $expired->fresh()->status);
    }),

    'FIN-05' => inTransaction(function (OrderService $service): void {
        $owner = merchant('fin-dup-webhook');
        [$order, $event] = sandboxEvent($service, $owner);
        $order->webhookLogs()->create([
            'event' => $event->event,
            'event_id' => $event->event_id,
            'url' => 'https://example.test/webhook',
            'payload' => $event->payload,
            'response_code' => 200,
            'response_body' => null,
            'success' => true,
            'attempt' => 1,
            'error_label' => null,
        ]);
        $event->forceFill(['status' => 'queued', 'publication_generation' => 1, 'dispatch_attempts' => 1])->save();
        $job = new SendWebhook($order, $event->event, $event->event_id, 1, SendWebhook::OUTBOX_JOB_VERSION);
        $job->handle();
        $fresh = $event->fresh();
        same('delivered', $fresh->status);
        same(true, $fresh->delivered_at !== null);
        same(1, $order->webhookLogs()->count());
        Http::assertNothingSent();
    }),

    'FIN-06' => inTransaction(function (): void {
        // Empty dataset handling and explicit unknown upstream totals.
        same(0, (int) DB::table('orders')->count(), 'expected empty orders in rollback scope');
        $exit = Artisan::call('orders:reconcile-report', ['--json' => true]);
        same(0, $exit);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same(0, $report['status_counts']['totals_by_environment']['overall']);
        same(0, $report['pending_orders']['total_matching']);
        same(false, $report['pending_orders']['truncated']);
        same(null, $report['unknown_upstream_totals']['upstream_provider_settled_unmatched']);
        same(null, $report['unknown_upstream_totals']['external_duplicate_credit_confirmation']);
        Http::assertNothingSent();
    }),

    'FIN-07' => inTransaction(function (OrderService $service): void {
        // Default masking vs explicit --include-identifiers private CLI option.
        $merchantA = merchant('fin-mask-a');
        $merchantB = merchant('fin-mask-b');
        account($merchantA, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'MID-MASK-1']]);
        account($merchantB, ['provider' => 'paytm_business', 'credentials' => ['mid' => 'MID-MASK-2']]);

        $a = $service->create($merchantA, ['amount' => '18.00', 'client_order_id' => 'mask-a']);
        $b = $service->create($merchantB, ['amount' => '18.00', 'client_order_id' => 'mask-b']);
        Order::whereKey($a->id)->update(['status' => Order::PAID, 'utr' => '555444333222', 'provider_txn_id' => 'TXN-SECRET-REF-1', 'verified_by' => 'provider', 'paid_at' => now()]);
        Order::whereKey($b->id)->update(['status' => Order::PAID, 'utr' => '555444333222', 'provider_txn_id' => 'TXN-SECRET-REF-1', 'verified_by' => 'provider', 'paid_at' => now()]);

        Artisan::call('orders:reconcile-report', ['--json' => true]);
        $maskedJson = Artisan::output();
        same(false, str_contains($maskedJson, '555444333222'));
        same(false, str_contains($maskedJson, 'TXN-SECRET-REF-1'));

        Artisan::call('orders:reconcile-report', ['--json' => true, '--include-identifiers' => true]);
        $unmaskedJson = Artisan::output();
        $decoded = json_decode($unmaskedJson, true, 512, JSON_THROW_ON_ERROR);
        same(false, $decoded['privacy']['sensitive_identifiers_masked']);
        same(true, $decoded['privacy']['sensitive_identifiers_included']);
        same('555444333222', $decoded['conflicting_references']['potential_utr_collisions']['items'][0]['utr_ref']);
        same('TXN-SECRET-REF-1', $decoded['conflicting_references']['potential_provider_txn_collisions']['items'][0]['provider_txn_ref']);
        Http::assertNothingSent();
    }),

    'FIN-08' => inTransaction(function (OrderService $service): void {
        // Live vs Sandbox distinction & potential cross-provider / cross-environment collision classification.
        $mA = merchant('fin-ns-a');
        $mB = merchant('fin-ns-b');
        $pg = account($mA, ['provider' => 'paytm_pg', 'credentials' => ['environment' => 'production', 'mid' => 'PG-MID-1', 'merchant_key' => 'PG-KEY-1']]);
        $pp = account($mB, ['provider' => 'phonepe_pg', 'credentials' => ['environment' => 'production', 'client_id' => 'PP-1', 'client_secret' => 'PP-SEC']]);

        $oPg = $service->create($mA, ['amount' => '15.00', 'client_order_id' => 'ns-pg']);
        $oPp = $service->create($mB, ['amount' => '15.00', 'client_order_id' => 'ns-pp']);
        Order::whereKey($oPg->id)->update(['status' => Order::PAID, 'utr' => '121212121212', 'provider_txn_id' => 'SHARED-PROV-01', 'verified_by' => 'provider', 'paid_at' => now()]);
        Order::whereKey($oPp->id)->update(['status' => Order::PAID, 'utr' => '131313131313', 'provider_txn_id' => 'SHARED-PROV-01', 'verified_by' => 'provider', 'paid_at' => now()]);

        $sb1 = $service->create($mA, ['amount' => '25.00', 'client_order_id' => 'ns-sb1'], Order::SANDBOX);
        $sb2 = $service->create($mA, ['amount' => '25.00', 'client_order_id' => 'ns-sb2'], Order::SANDBOX);
        Order::whereKey($sb1->id)->update(['status' => Order::PAID, 'provider_txn_id' => 'MIXED-ENV-99', 'verified_by' => 'sandbox', 'paid_at' => now()->addMinute(), 'original_expires_at' => now()->subMinute()]);
        $liveEnv = $service->create($mA, ['amount' => '25.00', 'client_order_id' => 'ns-live-env']);
        Order::whereKey($liveEnv->id)->update(['payment_account_id' => $pg->id, 'status' => Order::PAID, 'utr' => '141414141414', 'provider_txn_id' => 'MIXED-ENV-99', 'verified_by' => 'provider', 'paid_at' => now()]);

        Artisan::call('orders:reconcile-report', ['--json' => true, '--include-identifiers' => true]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same(2, $report['status_counts']['totals_by_environment'][Order::SANDBOX]);
        same(3, $report['status_counts']['totals_by_environment'][Order::LIVE]);
        same('sandbox_paid_after_expiry', $report['post_expiry_paid_orders']['other_paid_after_original_expiry']['items'][0]['classification']);

        $byRef = [];
        foreach ($report['conflicting_references']['potential_provider_txn_collisions']['items'] as $item) {
            $byRef[$item['provider_txn_ref']] = $item;
        }
        same('cross_provider', $byRef['SHARED-PROV-01']['collision_scope']);
        same(['paytm_pg', 'phonepe_pg'], $byRef['SHARED-PROV-01']['providers']);
        same('cross_environment', $byRef['MIXED-ENV-99']['collision_scope']);
        same(['live', 'sandbox'], $byRef['MIXED-ENV-99']['environments']);
        Http::assertNothingSent();
    }),

    'FIN-09' => inTransaction(function (OrderService $service): void {
        // Truncated results clearly report total_matching vs returned vs truncated.
        $owner = merchant('fin-trunc');
        account($owner, ['provider' => 'manual', 'daily_limit' => null]);
        for ($i = 1; $i <= 7; $i++) {
            $o = $service->create($owner, ['amount' => '11.00', 'client_order_id' => 'trunc-'.$i]);
            Order::whereKey($o->id)->update(['expires_at' => now()->subMinute()]);
        }

        Artisan::call('orders:reconcile-report', ['--json' => true, '--limit' => 3]);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same(7, $report['pending_orders']['total_matching']);
        same(3, $report['pending_orders']['returned']);
        same(true, $report['pending_orders']['truncated']);
        same(3, $report['pending_orders']['limit']);
    }),

    'FIN-10' => inTransaction(function (OrderService $service): void {
        // Sensitive / malformed outbox error strings redacted; report not exposed on HTTP routes.
        $owner = merchant('fin-err-redact');
        [, $ev] = sandboxEvent($service, $owner);
        [$order2, $ev2] = sandboxEvent($service, $owner);
        $ev->forceFill([
            'status' => 'failed',
            'available_at' => now()->subMinute(),
            'last_error' => "auth bearer CANARY-TOK\x07 https://x.test?t=999",
        ])->save();
        $ev2->forceFill([
            'status' => 'blocked',
            'available_at' => now()->subMinute(),
            'last_error' => "Internal dump /var/priv?k=leaked888",
        ])->save();

        Artisan::call('orders:reconcile-report', ['--json' => true, '--include-identifiers' => true]);
        $out = Artisan::output();
        $report = json_decode($out, true, 512, JSON_THROW_ON_ERROR);
        same(false, str_contains($out, 'CANARY-TOK'));
        same(false, str_contains($out, 't=999'));
        same(false, str_contains($out, 'leaked888'));
        same('signature_or_auth_error', $report['webhook_delivery_gaps']['unresolved_or_due_outbox']['items'][0]['error_category']);
        same('redacted_unclassified_error', $report['webhook_delivery_gaps']['unresolved_or_due_outbox']['items'][1]['error_category']);

        foreach (app('router')->getRoutes() as $route) {
            same(false, str_contains(strtolower($route->uri()), 'reconcile'), 'Unexpected HTTP reconciliation route: '.$route->uri());
        }
    }),

    'FIN-11' => inTransaction(function (OrderService $service): void {
        // Larger synthetic dataset bounded timing and memory without mutations.
        $mA = merchant('fin-scale-a');
        $mB = merchant('fin-scale-b');
        account($mA, ['provider' => 'paytm_business', 'daily_limit' => null]);
        account($mB, ['provider' => 'paytm_pg', 'credentials' => ['environment' => 'production', 'mid' => 'M-SCALE', 'merchant_key' => 'K-SCALE'], 'daily_limit' => null]);

        for ($i = 1; $i <= 240; $i++) {
            $m = $i % 2 === 0 ? $mA : $mB;
            $o = $service->create($m, ['amount' => '19.00', 'client_order_id' => 'scale-'.$i]);
            if ($i <= 2) {
                Order::whereKey($o->id)->update(['status' => Order::PAID, 'utr' => '800800800800', 'provider_txn_id' => 'SCALE-COLL-1', 'verified_by' => 'provider', 'paid_at' => now()]);
            } elseif ($i <= 10) {
                Order::whereKey($o->id)->update(['status' => Order::PAID, 'utr' => '8008008008'.str_pad((string) $i, 2, '0', STR_PAD_LEFT), 'provider_txn_id' => 'SCALE-COLL-1', 'verified_by' => 'provider', 'paid_at' => now()]);
            } elseif ($i <= 100) {
                Order::whereKey($o->id)->update(['status' => Order::PAID, 'utr' => '810000000'.str_pad((string) $i, 3, '0', STR_PAD_LEFT), 'provider_txn_id' => 'SCALE-TXN-'.$i, 'verified_by' => 'provider', 'paid_at' => now()]);
            }
        }

        $startMs = hrtime(true) / 1e6;
        $memBefore = memory_get_usage(true);
        $exit = Artisan::call('orders:reconcile-report', ['--json' => true, '--limit' => 25]);
        $elapsedMs = (hrtime(true) / 1e6) - $startMs;
        $memDeltaMb = (memory_get_usage(true) - $memBefore) / (1024 * 1024);

        same(0, $exit);
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same(240, $report['status_counts']['totals_by_environment'][Order::LIVE]);
        same(140, $report['pending_orders']['total_matching']);
        same(25, $report['pending_orders']['returned']);
        same(true, $report['pending_orders']['truncated']);
        same(1, $report['conflicting_references']['potential_utr_collisions']['total_matching']);
        same(1, $report['conflicting_references']['potential_provider_txn_collisions']['total_matching']);
        same(true, $elapsedMs < 5000.0, 'Bounded latency exceeded: '.$elapsedMs.'ms');
        same(true, $memDeltaMb < 32.0, 'Bounded memory delta exceeded: '.$memDeltaMb.'MB');
        Http::assertNothingSent();
    }),

    'FIN-12' => inTransaction(function (OrderService $service): void {
        // Environment filtering (--environment=live|sandbox|all) and invalid-option rejection.
        $owner = merchant('fin-env-filter');
        account($owner, ['provider' => 'manual', 'daily_limit' => null]);
        $livePending = $service->create($owner, ['amount' => '21.00', 'client_order_id' => 'env-live-1'], Order::LIVE);
        Order::whereKey($livePending->id)->update(['expires_at' => now()->subMinute()]);
        $sbPending = $service->create($owner, ['amount' => '22.00', 'client_order_id' => 'env-sb-1'], Order::SANDBOX);
        Order::whereKey($sbPending->id)->update(['expires_at' => now()->subMinute()]);

        same(0, Artisan::call('orders:reconcile-report', ['--json' => true, '--environment' => 'live']));
        $liveReport = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same('live', $liveReport['diagnostics']['environment_filter']);
        same(1, $liveReport['status_counts']['totals_by_environment'][Order::LIVE]);
        same(0, $liveReport['status_counts']['totals_by_environment'][Order::SANDBOX]);
        same(1, $liveReport['pending_orders']['total_matching']);
        same('live', $liveReport['pending_orders']['items'][0]['environment']);

        same(0, Artisan::call('orders:reconcile-report', ['--json' => true, '--environment' => 'sandbox']));
        $sbReport = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        same('sandbox', $sbReport['diagnostics']['environment_filter']);
        same(0, $sbReport['status_counts']['totals_by_environment'][Order::LIVE]);
        same(1, $sbReport['status_counts']['totals_by_environment'][Order::SANDBOX]);
        same(1, $sbReport['pending_orders']['total_matching']);
        same('sandbox', $sbReport['pending_orders']['items'][0]['environment']);

        same(2, Artisan::call('orders:reconcile-report', ['--json' => true, '--environment' => 'staging']));
        Http::assertNothingSent();
    }),

    'FIN-13' => inTransaction(function (): void {
        // Query execution diagnostics timings, peak memory, and collision explanation fields.
        same(0, Artisan::call('orders:reconcile-report', ['--json' => true]));
        $report = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
        $diag = $report['diagnostics'] ?? [];
        foreach ([
            'status_counts', 'pending_orders', 'expired_orders', 'post_expiry_paid_orders',
            'review_orders', 'potential_utr_collisions', 'potential_provider_txn_collisions',
            'review_customer_utr_conflicts', 'paid_missing_evidence', 'allocation_discrepancies',
            'paid_missing_outbox', 'unresolved_or_due_outbox',
        ] as $section) {
            same(true, isset($diag['section_timings_ms'][$section]) && is_numeric($diag['section_timings_ms'][$section]), 'Missing timing for '.$section);
        }
        same(true, isset($diag['total_elapsed_ms']) && is_numeric($diag['total_elapsed_ms']));
        same(true, isset($diag['peak_memory_mb']) && is_numeric($diag['peak_memory_mb']) && $diag['peak_memory_mb'] > 0);
        same(true, is_string($report['conflicting_references']['potential_collision_explanation'] ?? null));
        same(true, str_contains($report['conflicting_references']['potential_collision_explanation'], 'inferring double financial credit'));
        Http::assertNothingSent();
    }),
];
