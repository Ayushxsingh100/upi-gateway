<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AdminAuditLog;
use App\Models\Order;
use App\Models\User;
use App\Services\WebhookHistoryService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class AdminController extends Controller
{
    public function manualPaymentOverride(Request $request, Order $order): never
    {
        Gate::forUser($request->user())->authorize('manual-payment-override');

        abort(403, 'Administrative payment override is unavailable.');
    }

    public function merchants()
    {
        $merchants = User::where('role', 'merchant')
            ->withCount([
                'orders' => fn ($q) => $q->where('environment', Order::LIVE),
                'orders as paid_orders_count' => fn ($q) => $q
                    ->where('environment', Order::LIVE)->where('status', Order::PAID),
            ])
            ->withSum(['orders as paid_amount' => fn ($q) => $q
                ->where('environment', Order::LIVE)->where('status', Order::PAID)], 'amount')
            ->latest()
            ->paginate(25);

        return view('admin.merchants', compact('merchants'));
    }

    public function toggleMerchant(Request $request, User $user)
    {
        $merchant = DB::transaction(function () use ($request, $user): User {
            $merchant = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            abort_if($merchant->isAdmin(), 403);

            $merchant->update(['is_active' => ! $merchant->is_active]);

            AdminAuditLog::create([
                'admin_id' => $request->user()->id,
                'action' => $merchant->is_active ? 'merchant_enabled' : 'merchant_disabled',
                'subject_type' => 'user',
                'subject_id' => $merchant->id,
                'meta' => ['email' => $merchant->email],
                'ip' => $request->ip(),
            ]);

            return $merchant;
        });

        return back()->with('status', "{$merchant->displayName()} ".($merchant->is_active ? 'enabled.' : 'disabled.'));
    }

    public function orders(Request $request)
    {
        $query = Order::with('user', 'paymentAccount')->latest();

        if ($status = $request->query('status')) {
            $query->where('status', $status);
        }

        return view('admin.orders', ['orders' => $query->paginate(30)->withQueryString()]);
    }

    /**
     * Admin view of a specific merchant order — read-only.
     * Logs the access for audit trail.
     */
    public function showOrder(Request $request, Order $order)
    {
        AdminAuditLog::create([
            'admin_id' => $request->user()->id,
            'action' => 'order_viewed',
            'subject_type' => 'order',
            'subject_id' => $order->id,
            'meta' => ['order_no' => $order->order_no, 'merchant_id' => $order->user_id],
            'ip' => $request->ip(),
        ]);

        $order->load('paymentAccount', 'user');
        $webhookHistory = app(WebhookHistoryService::class)->paginateDeliverySummary($order, $request->integer('webhooks_page', 1));

        return view('orders.show', [
            'order' => $order,
            'webhookHistory' => $webhookHistory,
            'readOnly' => true,
        ]);
    }
}
