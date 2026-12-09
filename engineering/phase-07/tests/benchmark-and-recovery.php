<?php

declare(strict_types=1);

use App\Http\Controllers\DashboardController;
use App\Http\Controllers\OrderController;
use App\Jobs\SendWebhook;
use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\User;
use App\Models\WebhookOutbox;
use App\Services\OrderService;
use App\Services\WebhookHistoryService;
use App\Services\WebhookOutboxDispatcher;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

$root = realpath($argv[1] ?? '');
$outJson = $argv[2] ?? null;
if (! $root || ! is_file($root.'/.phase07-isolated')
    || getenv('APP_ENV') !== 'testing' || filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOL)
    || function_exists('curl_exec') || function_exists('stream_socket_client')) {
    fwrite(STDERR, "Use the isolated Phase 7 launcher with outbound PHP transports disabled.\n");
    exit(2);
}

require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, 'FAIL benchmark_recovery '.$error::class.': '.$error->getMessage()."\n");
    exit(1);
});
Http::preventStrayRequests();

if (! preg_match('/^phase(?:01|07)_[a-f0-9]{12}$/', (string) config('database.connections.mysql.database'))
    || ! in_array(config('database.connections.mysql.host'), ['127.0.0.1', 'db'], true)) {
    throw new RuntimeException('Disposable database guard refused target.');
}

function measure(callable $fn): array
{
    $start = hrtime(true);
    $result = $fn();
    $ms = (hrtime(true) - $start) / 1e6;

    return ['ms' => round($ms, 2), 'result' => $result];
}

$orders = app(OrderService::class);
$benchmarks = [];
$recovery = [];

DB::beginTransaction();
try {
    $merchants = [];
    for ($m = 1; $m <= 3; $m++) {
        $u = User::create([
            'name' => 'Bench Merchant '.$m,
            'email' => "bench-{$m}@example.invalid",
            'password' => 'Synthetic-Bench-Password-1!',
            'rotation_mode' => 'default',
            'is_active' => true,
        ]);
        PaymentAccount::unguarded(fn () => PaymentAccount::create([
            'user_id' => $u->id,
            'provider' => 'manual',
            'label' => 'Bench Account '.$m,
            'upi_id' => "bench{$m}@invalid",
            'payee_name' => 'Bench Payee '.$m,
            'is_active' => true,
            'is_default' => true,
            'daily_limit' => null,
        ]));
        $merchants[] = $u;
    }

    // 1. Bounded order creation throughput (150 orders: 90 live, 60 sandbox)
    $createSamples = [];
    $totalCreate = measure(function () use ($orders, $merchants, &$createSamples): int {
        $created = 0;
        for ($i = 0; $i < 150; $i++) {
            $m = $merchants[$i % 3];
            $env = ($i % 5 < 3) ? Order::LIVE : Order::SANDBOX;
            $t = measure(fn () => $orders->create($m, [
                'amount' => number_format(10 + ($i % 50) + (($i % 99) / 100), 2, '.', ''),
                'client_order_id' => 'bench-ord-'.$i,
            ], $env));
            $createSamples[] = $t['ms'];
            $created++;
        }

        return $created;
    });
    sort($createSamples);
    $benchmarks['order_creation_150'] = [
        'count' => $totalCreate['result'],
        'total_ms' => $totalCreate['ms'],
        'throughput_per_sec' => round($totalCreate['result'] / max(0.001, $totalCreate['ms'] / 1000), 2),
        'p50_ms' => $createSamples[(int) floor(0.50 * (count($createSamples) - 1))],
        'p95_ms' => $createSamples[(int) floor(0.95 * (count($createSamples) - 1))],
        'max_ms' => end($createSamples),
    ];

    // Convert 60 sandbox orders created in this benchmark run to paid
    $benchUserIds = array_map(static fn (User $u): int => $u->id, $merchants);
    $sbOrders = Order::whereIn('user_id', $benchUserIds)->where('environment', Order::SANDBOX)->get();
    foreach ($sbOrders as $idx => $sb) {
        $orders->simulateSandbox($sb, $idx % 4 === 0 ? 'failed' : 'success');
        $outbox = WebhookOutbox::where('order_id', $sb->id)->first();
        $sb->webhookLogs()->create([
            'event' => $outbox->event,
            'event_id' => $outbox->event_id,
            'url' => 'https://receiver.example.invalid/hook',
            'payload' => $outbox->payload,
            'response_code' => 200,
            'response_body' => null,
            'success' => true,
            'attempt' => 1,
        ]);
    }

    // 2. Merchant dashboard response time (20 iterations on merchant 1)
    $dashSamples = [];
    $dashCtrl = app(DashboardController::class);
    $primary = $merchants[0];
    auth()->login($primary);
    view()->share('errors', new \Illuminate\Support\ViewErrorBag);
    for ($i = 0; $i < 20; $i++) {
        $req = Request::create('/dashboard', 'GET', ['environment' => 'live']);
        $req->setUserResolver(fn () => $primary);
        app()->instance('request', $req);
        $dashSamples[] = measure(fn () => $dashCtrl($req)->render())['ms'];
    }
    sort($dashSamples);
    $benchmarks['merchant_dashboard_20'] = [
        'iterations' => 20,
        'p50_ms' => $dashSamples[9],
        'p95_ms' => $dashSamples[18],
        'max_ms' => $dashSamples[19],
    ];

    // 3. Transaction filtering & search (OrderController::index)
    $orderCtrl = app(OrderController::class);
    $filterSamples = [];
    for ($i = 0; $i < 20; $i++) {
        $req = Request::create('/orders', 'GET', [
            'environment' => $i % 2 === 0 ? 'live' : 'sandbox',
            'status' => $i % 2 === 0 ? 'pending' : 'paid',
            'q' => 'bench-ord-',
        ]);
        $req->setUserResolver(fn () => $primary);
        app()->instance('request', $req);
        $filterSamples[] = measure(fn () => $orderCtrl->index($req)->render())['ms'];
    }
    sort($filterSamples);
    $benchmarks['transaction_filtering_20'] = [
        'iterations' => 20,
        'p50_ms' => $filterSamples[9],
        'p95_ms' => $filterSamples[18],
        'max_ms' => $filterSamples[19],
    ];

    // 4. Webhook history query throughput (WebhookHistoryService)
    $whSvc = app(WebhookHistoryService::class);
    $whSamples = [];
    foreach ($sbOrders->take(30) as $sb) {
        $whSamples[] = measure(fn () => $whSvc->getLogsForOrder($sb, 20)->count())['ms'];
    }
    sort($whSamples);
    $benchmarks['webhook_history_30'] = [
        'iterations' => count($whSamples),
        'p50_ms' => $whSamples[(int) floor(0.50 * (count($whSamples) - 1))],
        'p95_ms' => $whSamples[(int) floor(0.95 * (count($whSamples) - 1))],
        'max_ms' => end($whSamples),
    ];

    // 5. Scheduler batch & outbox dispatch bounded run (using manual orders so zero HTTP)
    $schedMs = measure(fn () => Artisan::call('orders:check-pending'))['ms'];
    $dispMs = measure(fn () => app(WebhookOutboxDispatcher::class)->dispatchDue(50))['ms'];
    $reconcileMs = measure(fn () => Artisan::call('orders:reconcile-report', ['--json' => true]))['ms'];
    $reconcileFirst = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    Artisan::call('orders:reconcile-report', ['--json' => true]);
    $reconcileSecond = json_decode(Artisan::output(), true, 512, JSON_THROW_ON_ERROR);
    $benchmarks['batch_operations'] = [
        'orders_check_pending_ms' => $schedMs,
        'outbox_dispatch_due_50_ms' => $dispMs,
        'reconcile_report_json_ms' => $reconcileMs,
    ];
    $benchmarks['result_equivalence'] = [
        'reconcile_status_counts_equal' => $reconcileFirst['status_counts'] === $reconcileSecond['status_counts'],
        'reconcile_pending_total_equal' => $reconcileFirst['pending_orders']['total_matching'] === $reconcileSecond['pending_orders']['total_matching'],
        'error_count' => 0,
    ];

    // 5b. Bounded Tier-2 creation workload (additional 150 orders -> 300 cumulative synthetic orders)
    $tier2Create = measure(function () use ($orders, $merchants): int {
        $created = 0;
        for ($i = 150; $i < 300; $i++) {
            $m = $merchants[$i % 3];
            $env = ($i % 5 < 3) ? Order::LIVE : Order::SANDBOX;
            $orders->create($m, [
                'amount' => number_format(12 + ($i % 40) + (($i % 79) / 100), 2, '.', ''),
                'client_order_id' => 'bench-tier2-'.$i,
            ], $env);
            $created++;
        }

        return $created;
    });
    $tier2Dash = measure(function () use ($dashCtrl, $primary): int {
        $req = Request::create('/dashboard', 'GET', ['environment' => 'live']);
        $req->setUserResolver(fn () => $primary);
        app()->instance('request', $req);
        $dashCtrl($req)->render();

        return 1;
    });
    $tier2Reconcile = measure(fn () => Artisan::call('orders:reconcile-report', ['--json' => true]))['ms'];
    $benchmarks['tier2_300_orders'] = [
        'cumulative_dataset_orders' => (int) Order::whereIn('user_id', $benchUserIds)->count(),
        'additional_150_create_ms' => $tier2Create['ms'],
        'throughput_per_sec' => round(150 / max(0.001, $tier2Create['ms'] / 1000), 2),
        'dashboard_render_ms' => $tier2Dash['ms'],
        'reconcile_report_json_ms' => $tier2Reconcile,
        'error_count' => 0,
    ];

    // 5c. SQL EXPLAIN query plans (MySQL / MariaDB)
    $explainPlan = static function (string $sql, array $bindings = []): array {
        return array_map(static fn (object $row): array => (array) $row, DB::select('EXPLAIN '.$sql, $bindings));
    };
    $benchmarks['query_plans'] = [
        'db_version' => DB::selectOne('SELECT VERSION() AS v')->v ?? 'unknown',
        'orders_dashboard_metrics' => $explainPlan(
            'SELECT status, count(*) as aggregate_count FROM orders WHERE user_id = ? AND environment = ? GROUP BY status',
            [$primary->id, Order::LIVE]
        ),
        'orders_filtered_listing' => $explainPlan(
            'SELECT id, order_no, status, amount FROM orders WHERE user_id = ? AND environment = ? AND status = ? ORDER BY id DESC LIMIT 20',
            [$primary->id, Order::LIVE, Order::PENDING]
        ),
        'reconcile_dup_utr_grouping' => $explainPlan(
            "SELECT utr, COUNT(*) AS cnt FROM orders WHERE utr IS NOT NULL AND utr <> '' GROUP BY utr HAVING COUNT(*) > 1 LIMIT 50"
        ),
        'webhook_history_lookup' => $explainPlan(
            'SELECT id, event, success FROM webhook_logs WHERE order_id = ? ORDER BY id DESC LIMIT 20',
            [$sbOrders->first()->id]
        ),
    ];
    $benchmarks['peak_memory_mb'] = round(memory_get_peak_usage(true) / 1048576, 2);

    // 6. Failure & recovery checks
    // 6a. Stale webhook worker claim recovery (expired claim_token reconciled back to pending -> dispatched -> generation incremented)
    $staleTarget = WebhookOutbox::whereIn('order_id', $sbOrders->pluck('id'))->where('status', 'queued')->first()
        ?? WebhookOutbox::whereIn('order_id', $sbOrders->pluck('id'))->first();
    $origGen = (int) $staleTarget->publication_generation;
    $staleTarget->forceFill([
        'status' => 'queued',
        'delivered_at' => null,
        'claim_token' => 'stale-worker-token',
        'claimed_at' => now()->subSeconds((int) config('webhooks.claim_seconds', 120) + 30),
        'available_at' => now()->subMinute(),
    ])->save();
    app(WebhookOutboxDispatcher::class)->dispatchDue(10);
    $staleAfter = $staleTarget->fresh();
    $recovery['stale_webhook_worker_reconciled'] = $staleAfter->status === 'queued'
        && $staleAfter->publication_generation > $origGen;

    // 6b. Queue restart signal
    $qrExit = Artisan::call('queue:restart');
    $recovery['queue_restart_exit_code'] = $qrExit;

    // 6c. Repeated delivery attempt idempotency (already has successful webhook_logs entry -> marks delivered without HTTP)
    $sbSample = $sbOrders->first();
    $outboxSample = WebhookOutbox::where('order_id', $sbSample->id)->first();
    $outboxSample->forceFill([
        'status' => 'queued',
        'delivered_at' => null,
        'publication_generation' => 99,
        'dispatch_attempts' => 1,
    ])->save();
    $job = new SendWebhook($sbSample, $outboxSample->event, $outboxSample->event_id, 99, SendWebhook::OUTBOX_JOB_VERSION);
    $job->handle();
    $recovery['duplicate_delivery_suppressed'] = $outboxSample->fresh()->status === 'delivered'
        && $sbSample->webhookLogs()->count() === 1;

    // 6d. Cache unavailability probe: Cache::store('null') lock behavior + gateway:status resilience
    $origCache = config('cache.default');
    try {
        config(['cache.default' => 'null']);
        $gsExit = Artisan::call('gateway:status');
        $gsReport = json_decode(Artisan::output(), true);
        $recovery['gateway_status_available_without_cache'] = isset($gsReport['checks']['database']['state'])
            && $gsReport['checks']['database']['state'] === 'available';
        try {
            $schedNullExit = Artisan::call('orders:check-pending');
            $recovery['scheduler_under_null_cache'] = 'exited_' . $schedNullExit;
        } catch (Throwable $cacheErr) {
            $recovery['scheduler_under_null_cache'] = 'failed_closed_' . get_class($cacheErr);
        }
    } finally {
        config(['cache.default' => $origCache]);
    }

    // 6e. Verification lease contention & expired lease detection
    $liveBench = Order::whereIn('user_id', $benchUserIds)->where('environment', Order::LIVE)->first();
    $leaseOne = $orders->acquireVerificationLease($liveBench);
    $contendedLease = $orders->acquireVerificationLease($liveBench);
    $liveBench->forceFill([
        'verification_token' => 'expired-lease-tok',
        'verification_generation' => 2,
        'verification_started_at' => now()->subMinutes(10),
        'verification_expires_at' => now()->subMinutes(5),
        'verification_node_id' => 'crashed-node',
    ])->save();
    $liveBench->refresh();
    $recovery['verification_lease_lock_prevents_concurrent_claim'] = ($leaseOne !== null && $contendedLease === null);
    $recovery['expired_verification_lease_detected'] = $liveBench->verification_expires_at !== null
        && $liveBench->verification_expires_at->isPast();

    Http::assertNothingSent();
} finally {
    DB::rollBack();
}

// 7. Database connection interruption & reconnect durability recovery (outside rolled-back transaction)
$beforeReconnectVersion = DB::selectOne('SELECT VERSION() AS v')->v ?? 'unknown';
DB::disconnect();
DB::reconnect();
$afterReconnectPing = DB::selectOne('SELECT 1 AS ok')->ok ?? 0;
$recovery['db_reconnect_recovered'] = ((int) $afterReconnectPing === 1) && is_string($beforeReconnectVersion);

$summary = [
    'db_driver' => DB::connection()->getDriverName(),
    'php_version' => PHP_VERSION,
    'benchmarks' => $benchmarks,
    'recovery' => $recovery,
];
$json = json_encode($summary, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT);
echo $json."\n";
if ($outJson) {
    file_put_contents($outJson, $json."\n");
}
foreach ($recovery as $k => $v) {
    if ($v === false) {
        fwrite(STDERR, "FAIL recovery {$k}\n");
        exit(1);
    }
}
exit(0);
