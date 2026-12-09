<?php

namespace App\Console\Commands;

use App\Models\Order;
use App\Models\PaymentAccount;
use App\Models\WebhookOutbox;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Read-only financial and webhook reconciliation diagnostic report.
 *
 * Inspects persisted order, payment account, outbox, and delivery state without
 * mutating any records, confirming payments, exposing raw credentials/errors,
 * or contacting payment providers. Intended strictly for private CLI execution.
 */
class OrdersReconcileReport extends Command
{
    protected $signature = 'orders:reconcile-report
        {--json : Output the complete diagnostic report as JSON}
        {--limit=50 : Maximum bounded sample rows per diagnostic section (1-500)}
        {--environment=all : Filter report scope to all, live, or sandbox records}
        {--include-identifiers : Private operator mode: reveal full order_no, event_id, UTR, and provider_txn_id values (handle output as confidential)}';

    protected $description = 'Generate a read-only, privacy-preserving CLI reconciliation report (never expose over HTTP)';

    public function handle(): int
    {
        $totalStart = hrtime(true);
        $limit = max(1, min(500, (int) $this->option('limit')));
        $envFilter = strtolower(trim((string) $this->option('environment')));
        if (! in_array($envFilter, ['all', Order::LIVE, Order::SANDBOX], true)) {
            $this->error('Invalid --environment value. Allowed values: all, live, sandbox.');

            return self::INVALID;
        }
        $scopedEnv = $envFilter === 'all' ? null : $envFilter;
        $includeIdentifiers = (bool) $this->option('include-identifiers');
        $now = CarbonImmutable::now();
        $graceHours = max(0, (int) config('gateway.late_payment_grace_hours', 24));
        $timings = [];

        $statusBreakdown = $this->timed('status_counts', $timings, fn () => $this->collectStatusCounts($scopedEnv));
        $pendingOrders = $this->timed('pending_orders', $timings, fn () => $this->collectPendingOrders($limit, $includeIdentifiers, $scopedEnv));
        $expiredOrders = $this->timed('expired_orders', $timings, fn () => $this->collectExpiredOrders($limit, $includeIdentifiers, $scopedEnv));
        $postExpiryPaid = $this->timed('post_expiry_paid_orders', $timings, fn () => $this->collectPostExpiryPaidOrders($limit, $includeIdentifiers, $scopedEnv));
        $reviewOrders = $this->timed('review_orders', $timings, fn () => $this->collectReviewOrders($limit, $includeIdentifiers, $scopedEnv));
        $duplicateUtrs = $this->timed('potential_utr_collisions', $timings, fn () => $this->collectPotentialReferenceCollisions('utr', $limit, $includeIdentifiers, $scopedEnv));
        $duplicateProviderTxns = $this->timed('potential_provider_txn_collisions', $timings, fn () => $this->collectPotentialReferenceCollisions('provider_txn_id', $limit, $includeIdentifiers, $scopedEnv));
        $customerUtrConflicts = $this->timed('review_customer_utr_conflicts', $timings, fn () => $this->collectCustomerUtrConflicts($limit, $includeIdentifiers, $scopedEnv));
        $paidMissingEvidence = $this->timed('paid_missing_evidence', $timings, fn () => $this->collectPaidMissingEvidence($limit, $includeIdentifiers, $scopedEnv));
        $allocationDiscrepancies = $this->timed('allocation_discrepancies', $timings, fn () => $this->collectAllocationDiscrepancies($limit, $includeIdentifiers, $scopedEnv));
        $paidMissingOutbox = $this->timed('paid_missing_outbox', $timings, fn () => $this->collectPaidMissingOutbox($limit, $includeIdentifiers, $scopedEnv));
        $unresolvedOutbox = $this->timed('unresolved_or_due_outbox', $timings, fn () => $this->collectUnresolvedOutbox($now, $limit, $includeIdentifiers, $scopedEnv));

        $totalElapsedMs = round((hrtime(true) - $totalStart) / 1e6, 2);

        $report = [
            'generated_at' => $now->toIso8601String(),
            'read_only' => true,
            'environment_filter' => $envFilter,
            'privacy' => [
                'sensitive_identifiers_masked' => ! $includeIdentifiers,
                'sensitive_identifiers_included' => $includeIdentifiers,
                'raw_errors_redacted' => true,
                'internal_database_ids_omitted' => true,
                'notice' => $includeIdentifiers
                    ? 'Private operator mode active: full references are unmasked. Protect this output as confidential financial data.'
                    : 'Default privacy mode: order_no, event_id, UTR, and provider_txn_id are masked; pass --include-identifiers only in a secure operator session.',
            ],
            'snapshot_consistency' => [
                'atomic_snapshot' => false,
                'note' => 'Queries run sequentially without a single point-in-time snapshot and may reflect slightly different moments during concurrent database writes.',
            ],
            'diagnostics' => [
                'environment_filter' => $envFilter,
                'section_timings_ms' => $timings,
                'total_elapsed_ms' => $totalElapsedMs,
                'peak_memory_mb' => round(memory_get_peak_usage(true) / 1048576, 2),
            ],
            'late_payment_grace_hours' => $graceHours,
            'status_counts' => $statusBreakdown,
            'unknown_upstream_totals' => [
                'upstream_provider_settled_unmatched' => null,
                'upstream_provider_reversed_or_chargeback' => null,
                'external_duplicate_credit_confirmation' => null,
                'note' => 'Local database inspection only; upstream provider settlement, reversal, and multi-account identity scopes remain unknown without authorized provider evidence.',
            ],
            'pending_orders' => $pendingOrders,
            'expired_orders' => $expiredOrders,
            'post_expiry_paid_orders' => $postExpiryPaid,
            'review_orders_awaiting_merchant_check' => $reviewOrders,
            'conflicting_references' => [
                'potential_collision_explanation' => 'Potential collisions group identical non-empty references across orders without assuming upstream uniqueness or inferring double financial credit. Cross-provider and cross-environment collisions are common when distinct providers or sandbox fixtures emit similar format strings; same-provider collisions across local accounts may reflect duplicate settlement references or shared upstream MIDs and must be verified with provider-side statements before taking financial action.',
                'potential_utr_collisions' => $duplicateUtrs,
                'potential_provider_txn_collisions' => $duplicateProviderTxns,
                'review_customer_utr_matching_paid' => $customerUtrConflicts,
            ],
            'unmatched_evidence' => [
                'paid_missing_evidence' => $paidMissingEvidence,
                'allocation_discrepancies' => $allocationDiscrepancies,
            ],
            'webhook_delivery_gaps' => [
                'paid_orders_missing_outbox' => $paidMissingOutbox,
                'unresolved_or_due_outbox' => $unresolvedOutbox,
            ],
        ];

        if ($this->option('json')) {
            if ($includeIdentifiers) {
                fwrite(STDERR, "SECURITY WARNING: --include-identifiers enabled; unmasked financial references emitted. Handle as confidential.\n");
            }
            $this->line(json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
        } else {
            if ($includeIdentifiers) {
                $this->warn('SECURITY WARNING: --include-identifiers enabled; unmasked financial references emitted. Handle as confidential.');
            }
            $this->info('UPI Gateway Read-Only Reconciliation Report ('.$report['generated_at'].', scope='.$envFilter.')');
            $this->line('Totals -> Live: '.$statusBreakdown['totals_by_environment'][Order::LIVE]
                .' | Sandbox: '.$statusBreakdown['totals_by_environment'][Order::SANDBOX]
                .' | Overall: '.$statusBreakdown['totals_by_environment']['overall']);
            $this->line('Pending: '.$pendingOrders['total_matching'].' (shown '.$pendingOrders['returned'].')'
                .' | Expired: '.$expiredOrders['total_matching'].' (shown '.$expiredOrders['returned'].')'
                .' | Review: '.$reviewOrders['total_matching'].' (shown '.$reviewOrders['returned'].')');
            $this->line('Post-expiry paid -> Conclusive late provider workflow: '.$postExpiryPaid['conclusive_late_payment_recoveries']['total_matching']
                .' | Other post-expiry paid: '.$postExpiryPaid['other_paid_after_original_expiry']['total_matching']);
            $this->line('Potential collisions -> UTR: '.$duplicateUtrs['total_matching']
                .' | Provider Txn ID: '.$duplicateProviderTxns['total_matching']
                .' | Review vs Paid UTR: '.$customerUtrConflicts['total_matching']);
            $this->line('Evidence/Outbox gaps -> Paid missing evidence: '.$paidMissingEvidence['total_matching']
                .' | Allocation discrepancies: '.$allocationDiscrepancies['total_matching']
                .' | Paid missing outbox: '.$paidMissingOutbox['total_matching']
                .' | Unresolved/due outbox: '.$unresolvedOutbox['total_matching']);
            $this->line('Elapsed: '.$totalElapsedMs.'ms | Peak Memory: '.$report['diagnostics']['peak_memory_mb'].'MB | Upstream provider totals: UNKNOWN (sequential non-atomic read)');
        }

        return self::SUCCESS;
    }

    private function timed(string $name, array &$timings, callable $fn): mixed
    {
        $start = hrtime(true);
        $result = $fn();
        $timings[$name] = round((hrtime(true) - $start) / 1e6, 2);

        return $result;
    }

    private function collectStatusCounts(?string $scopedEnv): array
    {
        $rows = DB::table('orders')
            ->when($scopedEnv !== null, fn ($q) => $q->where('environment', $scopedEnv))
            ->selectRaw('environment, status, COUNT(*) AS total')
            ->groupBy('environment', 'status')
            ->orderBy('environment')
            ->orderBy('status')
            ->get();

        $byEnvironment = [Order::LIVE => [], Order::SANDBOX => []];
        $envTotals = [Order::LIVE => 0, Order::SANDBOX => 0, 'other' => 0];
        $flat = [];

        foreach ($rows as $row) {
            $env = (string) $row->environment;
            $status = (string) $row->status;
            $count = (int) $row->total;
            $flat[] = ['environment' => $env, 'status' => $status, 'count' => $count];

            if (array_key_exists($env, $byEnvironment)) {
                $byEnvironment[$env][$status] = $count;
                $envTotals[$env] += $count;
            } else {
                $byEnvironment[$env][$status] = $count;
                $envTotals['other'] += $count;
            }
        }

        return [
            'rows' => $flat,
            'by_environment' => $byEnvironment,
            'totals_by_environment' => [
                Order::LIVE => $envTotals[Order::LIVE],
                Order::SANDBOX => $envTotals[Order::SANDBOX],
                'overall' => array_sum($envTotals),
            ],
        ];
    }

    private function collectPendingOrders(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = Order::query()
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'orders.payment_account_id')
            ->where('orders.status', Order::PENDING)
            ->when($scopedEnv !== null, fn ($q) => $q->where('orders.environment', $scopedEnv));

        $total = (int) (clone $base)->count('orders.id');
        $items = (clone $base)
            ->orderBy('orders.id')
            ->limit($limit)
            ->get([
                'orders.order_no',
                'orders.environment',
                'orders.amount',
                'orders.expires_at',
                'orders.last_checked_at',
                DB::raw("COALESCE(pa.provider, CASE WHEN orders.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END) AS provider_namespace"),
            ])
            ->map(fn ($o) => [
                'order_ref' => $this->formatIdentifier($o->order_no, $includeIdentifiers),
                'environment' => (string) $o->environment,
                'provider' => (string) $o->provider_namespace,
                'amount' => (string) $o->amount,
                'past_expiry' => $o->expires_at !== null && CarbonImmutable::parse($o->expires_at)->isPast(),
                'expires_at' => $o->expires_at ? CarbonImmutable::parse($o->expires_at)->toIso8601String() : null,
                'last_checked_at' => $o->last_checked_at ? CarbonImmutable::parse($o->last_checked_at)->toIso8601String() : null,
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectExpiredOrders(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = Order::query()
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'orders.payment_account_id')
            ->where('orders.status', Order::EXPIRED)
            ->when($scopedEnv !== null, fn ($q) => $q->where('orders.environment', $scopedEnv));

        $total = (int) (clone $base)->count('orders.id');
        $items = (clone $base)
            ->orderBy('orders.id')
            ->limit($limit)
            ->get([
                'orders.id',
                'orders.order_no',
                'orders.environment',
                'orders.amount',
                'orders.expires_at',
                'orders.original_expires_at',
                DB::raw("COALESCE(pa.provider, CASE WHEN orders.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END) AS provider_namespace"),
            ])
            ->map(fn (Order $o) => [
                'order_ref' => $this->formatIdentifier($o->order_no, $includeIdentifiers),
                'environment' => (string) $o->environment,
                'provider' => (string) $o->provider_namespace,
                'amount' => (string) $o->amount,
                'within_late_grace' => $o->environment === Order::LIVE && $o->isWithinLatePaymentGrace(),
                'original_expires_at' => $o->originalExpiryDeadline()?->toIso8601String(),
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectPostExpiryPaidOrders(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $verifiable = PaymentAccount::STATUS_VERIFIABLE_PROVIDERS;

        $conclusiveQuery = DB::table('orders AS o')
            ->join('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->where('o.status', Order::PAID)
            ->where('o.environment', Order::LIVE)
            ->when($scopedEnv === Order::SANDBOX, fn ($q) => $q->whereRaw('1 = 0'))
            ->where('o.verified_by', 'provider')
            ->whereIn('pa.provider', $verifiable)
            ->whereNotNull('o.paid_at')
            ->whereRaw('o.paid_at > COALESCE(o.original_expires_at, o.expires_at)')
            ->where(function ($q) {
                $q->where(fn ($u) => $u->whereNotNull('o.utr')->where('o.utr', '!=', ''))
                    ->orWhere(fn ($t) => $t->whereNotNull('o.provider_txn_id')->where('o.provider_txn_id', '!=', ''));
            });

        $conclusiveTotal = (int) (clone $conclusiveQuery)->count('o.id');
        $conclusiveItems = (clone $conclusiveQuery)
            ->orderBy('o.id')
            ->limit($limit)
            ->get([
                'o.order_no',
                'o.environment',
                'pa.provider AS provider_namespace',
                'o.amount',
                'o.verified_by',
                'o.original_expires_at',
                'o.expires_at',
                'o.paid_at',
            ])
            ->map(fn ($r) => [
                'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                'environment' => (string) $r->environment,
                'provider' => (string) $r->provider_namespace,
                'amount' => (string) $r->amount,
                'verified_by' => (string) $r->verified_by,
                'classification' => 'conclusive_late_provider_verification',
                'original_expires_at' => (string) ($r->original_expires_at ?? $r->expires_at),
                'paid_at' => (string) $r->paid_at,
            ])
            ->values()
            ->all();

        $otherQuery = DB::table('orders AS o')
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->where('o.status', Order::PAID)
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv))
            ->whereNotNull('o.paid_at')
            ->whereRaw('o.paid_at > COALESCE(o.original_expires_at, o.expires_at)')
            ->where(function ($q) use ($verifiable) {
                $q->where('o.environment', '!=', Order::LIVE)
                    ->orWhere('o.verified_by', '!=', 'provider')
                    ->orWhereNull('o.verified_by')
                    ->orWhereNull('pa.id')
                    ->orWhereNotIn('pa.provider', $verifiable)
                    ->orWhere(function ($noRef) {
                        $noRef->where(fn ($u) => $u->whereNull('o.utr')->orWhere('o.utr', '=', ''))
                            ->where(fn ($t) => $t->whereNull('o.provider_txn_id')->orWhere('o.provider_txn_id', '=', ''));
                    });
            });

        $otherTotal = (int) (clone $otherQuery)->count('o.id');
        $otherItems = (clone $otherQuery)
            ->orderBy('o.id')
            ->limit($limit)
            ->get([
                'o.order_no',
                'o.environment',
                DB::raw("COALESCE(pa.provider, CASE WHEN o.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END) AS provider_namespace"),
                'o.amount',
                'o.verified_by',
                'o.utr',
                'o.provider_txn_id',
                'o.original_expires_at',
                'o.expires_at',
                'o.paid_at',
            ])
            ->map(function ($r) use ($includeIdentifiers, $verifiable) {
                $hasRef = ($r->utr !== null && $r->utr !== '') || ($r->provider_txn_id !== null && $r->provider_txn_id !== '');
                $classification = match (true) {
                    $r->environment === Order::SANDBOX => 'sandbox_paid_after_expiry',
                    $r->verified_by === 'admin_override' => 'admin_override_after_expiry',
                    $r->verified_by === 'utr_review' => 'customer_utr_review_after_expiry',
                    $r->verified_by === 'provider' && ! in_array($r->provider_namespace, $verifiable, true) => 'non_verifiable_provider_after_expiry',
                    $r->verified_by === 'provider' && ! $hasRef => 'provider_marked_without_reference_after_expiry',
                    default => 'unclassified_post_expiry_paid',
                };

                return [
                    'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                    'environment' => (string) $r->environment,
                    'provider' => (string) $r->provider_namespace,
                    'amount' => (string) $r->amount,
                    'verified_by' => $r->verified_by !== null ? (string) $r->verified_by : null,
                    'classification' => $classification,
                    'original_expires_at' => (string) ($r->original_expires_at ?? $r->expires_at),
                    'paid_at' => (string) $r->paid_at,
                ];
            })
            ->values()
            ->all();

        return [
            'conclusive_late_payment_recoveries' => $this->boundedSection($conclusiveTotal, $conclusiveItems, $limit),
            'other_paid_after_original_expiry' => $this->boundedSection($otherTotal, $otherItems, $limit),
        ];
    }

    private function collectPotentialReferenceCollisions(string $column, int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $providerExpr = "COALESCE(pa.provider, CASE WHEN o.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END)";

        $grouped = fn (): Builder => DB::table('orders AS o')
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv))
            ->whereNotNull("o.{$column}")
            ->where("o.{$column}", '!=', '')
            ->selectRaw("o.{$column} AS ref_value")
            ->selectRaw('COUNT(*) AS order_count')
            ->selectRaw('COUNT(DISTINCT o.user_id) AS distinct_merchant_count')
            ->selectRaw('COUNT(DISTINCT o.payment_account_id) AS distinct_account_count')
            ->selectRaw('COUNT(DISTINCT o.environment) AS distinct_environment_count')
            ->selectRaw("COUNT(DISTINCT {$providerExpr}) AS distinct_provider_count")
            ->selectRaw("GROUP_CONCAT(DISTINCT o.environment ORDER BY o.environment SEPARATOR ',') AS environments_csv")
            ->selectRaw("GROUP_CONCAT(DISTINCT {$providerExpr} ORDER BY {$providerExpr} SEPARATOR ',') AS providers_csv")
            ->groupBy("o.{$column}")
            ->havingRaw('COUNT(*) > 1');

        $totalGroups = (int) DB::query()->fromSub($grouped()->select("o.{$column}"), 'collision_groups')->count();

        $rows = $grouped()
            ->orderByDesc('order_count')
            ->orderBy("o.{$column}")
            ->limit($limit)
            ->get();

        $fieldKey = $column === 'utr' ? 'utr_ref' : 'provider_txn_ref';
        $items = $rows->map(function ($r) use ($fieldKey, $includeIdentifiers) {
            $envs = $r->environments_csv ? explode(',', (string) $r->environments_csv) : [];
            $providers = $r->providers_csv ? explode(',', (string) $r->providers_csv) : [];
            $scope = match (true) {
                (int) $r->distinct_environment_count > 1 => 'cross_environment',
                (int) $r->distinct_provider_count > 1 => 'cross_provider',
                default => 'same_provider_namespace',
            };

            return [
                $fieldKey => $this->formatIdentifier((string) $r->ref_value, $includeIdentifiers),
                'classification' => 'potential_collision',
                'confirmed_duplicate_credit' => false,
                'collision_scope' => $scope,
                'environments' => $envs,
                'providers' => $providers,
                'order_count' => (int) $r->order_count,
                'distinct_merchant_count' => (int) $r->distinct_merchant_count,
                'distinct_account_count' => (int) $r->distinct_account_count,
            ];
        })->values()->all();

        return $this->boundedSection($totalGroups, $items, $limit);
    }

    private function collectReviewOrders(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = DB::table('orders AS o')
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->where('o.status', Order::REVIEW)
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv));

        $total = (int) (clone $base)->count('o.id');
        $items = (clone $base)
            ->orderBy('o.id')
            ->limit($limit)
            ->get([
                'o.order_no',
                'o.environment',
                DB::raw("COALESCE(pa.provider, CASE WHEN o.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END) AS provider_namespace"),
                'o.amount',
                'o.customer_utr',
                'o.utr_submitted_at',
            ])
            ->map(fn ($r) => [
                'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                'environment' => (string) $r->environment,
                'provider' => (string) $r->provider_namespace,
                'amount' => (string) $r->amount,
                'customer_utr_present' => $r->customer_utr !== null && $r->customer_utr !== '',
                'utr_submitted_at' => $r->utr_submitted_at ? CarbonImmutable::parse($r->utr_submitted_at)->toIso8601String() : null,
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectCustomerUtrConflicts(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = DB::table('orders AS r')
            ->join('orders AS p', function ($join) {
                $join->on('p.utr', '=', 'r.customer_utr')
                    ->on('p.id', '!=', 'r.id');
            })
            ->where('r.status', Order::REVIEW)
            ->when($scopedEnv !== null, fn ($q) => $q->where('r.environment', $scopedEnv))
            ->whereNotNull('r.customer_utr')
            ->where('r.customer_utr', '!=', '')
            ->where('p.status', Order::PAID);

        $total = (int) (clone $base)->count('r.id');
        $items = (clone $base)
            ->orderBy('r.id')
            ->limit($limit)
            ->get([
                'r.order_no AS review_order_no',
                'r.environment AS review_environment',
                'p.order_no AS paid_order_no',
                'p.environment AS paid_environment',
                'r.user_id AS review_user_id',
                'p.user_id AS paid_user_id',
            ])
            ->map(fn ($r) => [
                'classification' => 'potential_customer_utr_collision',
                'review_order_ref' => $this->formatIdentifier($r->review_order_no, $includeIdentifiers),
                'review_environment' => (string) $r->review_environment,
                'paid_order_ref' => $this->formatIdentifier($r->paid_order_no, $includeIdentifiers),
                'paid_environment' => (string) $r->paid_environment,
                'same_merchant' => (int) $r->review_user_id === (int) $r->paid_user_id,
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectPaidMissingEvidence(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = DB::table('orders AS o')
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->where('o.status', Order::PAID)
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv))
            ->where(function ($q) {
                $q->whereNull('o.verified_by')
                    ->orWhere(function ($q2) {
                        $q2->where(fn ($q3) => $q3->whereNull('o.utr')->orWhere('o.utr', '=', ''))
                            ->where(fn ($q3) => $q3->whereNull('o.provider_txn_id')->orWhere('o.provider_txn_id', '=', ''));
                    });
            });

        $total = (int) (clone $base)->count('o.id');
        $items = (clone $base)
            ->orderBy('o.id')
            ->limit($limit)
            ->get([
                'o.order_no',
                'o.environment',
                DB::raw("COALESCE(pa.provider, CASE WHEN o.environment = 'sandbox' THEN 'sandbox' ELSE 'unknown' END) AS provider_namespace"),
                'o.verified_by',
                'o.utr',
                'o.provider_txn_id',
            ])
            ->map(fn ($r) => [
                'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                'environment' => (string) $r->environment,
                'provider' => (string) $r->provider_namespace,
                'verified_by' => $r->verified_by !== null ? (string) $r->verified_by : null,
                'has_utr' => $r->utr !== null && $r->utr !== '',
                'has_provider_txn_id' => $r->provider_txn_id !== null && $r->provider_txn_id !== '',
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectAllocationDiscrepancies(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = DB::table('orders AS o')
            ->leftJoin('payment_accounts AS pa', 'pa.id', '=', 'o.payment_account_id')
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv))
            ->where(function ($q) {
                $q->where(function ($live) {
                    $live->where('o.environment', Order::LIVE)
                        ->where(function ($bad) {
                            $bad->whereNull('pa.id')
                                ->orWhereColumn('pa.user_id', '!=', 'o.user_id');
                        });
                })->orWhere(function ($sandbox) {
                    $sandbox->where('o.environment', Order::SANDBOX)
                        ->whereNotNull('o.payment_account_id');
                });
            });

        $total = (int) (clone $base)->count('o.id');
        $items = (clone $base)
            ->orderBy('o.id')
            ->limit($limit)
            ->get([
                'o.order_no',
                'o.environment',
                'o.user_id AS order_user_id',
                'o.payment_account_id',
                'pa.user_id AS account_user_id',
                'pa.provider AS account_provider',
            ])
            ->map(fn ($r) => [
                'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                'environment' => (string) $r->environment,
                'provider' => $r->account_provider !== null ? (string) $r->account_provider : ($r->environment === Order::SANDBOX ? 'sandbox' : 'none'),
                'missing_payment_account' => $r->environment === Order::LIVE && $r->account_user_id === null,
                'merchant_account_mismatch' => $r->account_user_id !== null && (int) $r->account_user_id !== (int) $r->order_user_id,
                'unexpected_sandbox_account' => $r->environment === Order::SANDBOX && $r->payment_account_id !== null,
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectPaidMissingOutbox(int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = DB::table('orders AS o')
            ->leftJoin('webhook_outbox AS w', function ($join) {
                $join->on('w.order_id', '=', 'o.id')->where('w.event', '=', 'order.paid');
            })
            ->where('o.status', Order::PAID)
            ->when($scopedEnv !== null, fn ($q) => $q->where('o.environment', $scopedEnv))
            ->whereNull('w.id');

        $total = (int) (clone $base)->count('o.id');
        $items = (clone $base)
            ->orderBy('o.id')
            ->limit($limit)
            ->get(['o.order_no', 'o.environment', 'o.paid_at'])
            ->map(fn ($r) => [
                'order_ref' => $this->formatIdentifier($r->order_no, $includeIdentifiers),
                'environment' => (string) $r->environment,
                'paid_at' => $r->paid_at ? CarbonImmutable::parse($r->paid_at)->toIso8601String() : null,
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function collectUnresolvedOutbox(CarbonImmutable $now, int $limit, bool $includeIdentifiers, ?string $scopedEnv): array
    {
        $base = WebhookOutbox::query()
            ->when($scopedEnv !== null, fn ($q) => $q->where('environment', $scopedEnv))
            ->whereNull('delivered_at')
            ->where(function ($q) use ($now) {
                $q->whereIn('status', ['failed', 'blocked'])
                    ->orWhere(fn ($due) => $due->where('status', 'pending')->where('available_at', '<=', $now));
            });

        $total = (int) (clone $base)->count('id');
        $items = (clone $base)
            ->orderBy('id')
            ->limit($limit)
            ->get(['event_id', 'environment', 'event', 'status', 'dispatch_attempts', 'delivery_attempts', 'last_error', 'available_at'])
            ->map(fn (WebhookOutbox $w) => [
                'event_ref' => $this->formatIdentifier($w->event_id, $includeIdentifiers),
                'environment' => (string) $w->environment,
                'event' => (string) $w->event,
                'status' => (string) $w->status,
                'dispatch_attempts' => (int) $w->dispatch_attempts,
                'delivery_attempts' => (int) $w->delivery_attempts,
                'error_category' => $this->classifyOutboxError($w->last_error),
                'available_at' => $w->available_at?->toIso8601String(),
            ])
            ->values()
            ->all();

        return $this->boundedSection($total, $items, $limit);
    }

    private function boundedSection(int $totalMatching, array $items, int $limit): array
    {
        $returned = count($items);

        return [
            'total_matching' => $totalMatching,
            'returned' => $returned,
            'truncated' => $totalMatching > $returned,
            'limit' => $limit,
            'items' => $items,
        ];
    }

    private function formatIdentifier(?string $value, bool $includeIdentifiers): ?string
    {
        if ($value === null || $value === '') {
            return null;
        }
        if ($includeIdentifiers) {
            return $value;
        }

        $len = mb_strlen($value, 'UTF-8');
        if ($len <= 6) {
            return str_repeat('*', max(4, $len));
        }
        if ($len <= 10) {
            return mb_substr($value, 0, 1, 'UTF-8').'****'.mb_substr($value, -2, null, 'UTF-8');
        }

        return mb_substr($value, 0, 2, 'UTF-8').str_repeat('*', min(6, $len - 5)).mb_substr($value, -3, null, 'UTF-8');
    }

    private function classifyOutboxError(?string $raw): string
    {
        if ($raw === null || trim($raw) === '') {
            return 'none';
        }

        $trimmed = trim($raw);

        return match (true) {
            preg_match('/\bhttp_?4\d{2}\b/i', $trimmed) === 1 => 'http_4xx',
            preg_match('/\bhttp_?5\d{2}\b/i', $trimmed) === 1 => 'http_5xx',
            preg_match('/timeout|timed_out/i', $trimmed) === 1 => 'timeout',
            preg_match('/ssrf|blocked|unsafe|private_ip/i', $trimmed) === 1 => 'blocked_destination',
            preg_match('/ssl|tls|certificate/i', $trimmed) === 1 => 'tls_error',
            preg_match('/dns|resolve/i', $trimmed) === 1 => 'dns_error',
            preg_match('/connect|refused|reset|unreachable/i', $trimmed) === 1 => 'connection_error',
            preg_match('/signature|secret|auth/i', $trimmed) === 1 => 'signature_or_auth_error',
            default => 'redacted_unclassified_error',
        };
    }
}
