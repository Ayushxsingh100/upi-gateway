<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\User;
use App\Services\OrderService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderApiController extends Controller
{
    public function __construct(private OrderService $orders) {}

    public function store(Request $request): JsonResponse
    {
        $merchant = $request->user();
        $environment = $request->attributes->get('payment_environment', Order::LIVE);

        if ($request->headers->has('Idempotency-Key')) {
            $keys = $request->headers->all('Idempotency-Key');
            if (count($keys) !== 1 || preg_match('/\A[A-Za-z0-9._-]{16,128}\z/', $keys[0]) !== 1) {
                throw ValidationException::withMessages(['Idempotency-Key' => 'Use 16 to 128 ASCII letters, digits, periods, underscores or hyphens.']);
            }

            return $this->storeWithKey($request, $merchant, $environment, $keys[0]);
        }

        $data = $request->validate($this->rules($merchant, $environment));
        $order = $this->createOrder($merchant, $environment, $data);

        return $this->createdOrderResponse($order, 201);
    }

    private function storeWithKey(Request $request, User $merchant, string $environment, string $key): JsonResponse
    {
        $data = $request->validate($this->rules($merchant, $environment, uniqueReference: false));
        $canonical = [
            'version' => 1,
            'amount' => number_format((float) $data['amount'], 2, '.', ''),
            'client_order_id' => $data['client_order_id'],
            'payment_account_id' => isset($data['payment_account_id']) ? (int) $data['payment_account_id'] : null,
            'customer_name' => $data['customer_name'] ?? null,
            'customer_email' => $data['customer_email'] ?? null,
            'customer_mobile' => $data['customer_mobile'] ?? null,
            'note' => $data['note'] ?? null,
            'redirect_url' => $data['redirect_url'] ?? null,
        ];
        $digest = hash('sha256', json_encode($canonical, JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($request, $merchant, $environment, $key, $digest, $data) {
            // Use the same lock order as allocation in OrderService, including requests without a key.
            User::whereKey($merchant->id)->lockForUpdate()->firstOrFail();

            $scope = ['user_id' => $merchant->id, 'environment' => $environment, 'request_key' => $key];
            $reservation = DB::table('order_idempotency_keys')->where($scope)->first();
            if ($reservation) {
                if (! hash_equals($reservation->request_digest, $digest)) {
                    return response()->json(['message' => 'This idempotency key was already used for a different request.'], 409);
                }

                return $this->createdOrderResponse($merchant->orders()->where('environment', $environment)
                    ->findOrFail($reservation->order_id), 200);
            }

            $request->validate(['client_order_id' => [$this->uniqueReference($merchant, $environment)]]);
            $order = $this->createOrder($merchant, $environment, $data);
            DB::table('order_idempotency_keys')->insert($scope + ['request_digest' => $digest, 'order_id' => $order->id]);

            return $this->createdOrderResponse($order, 201);
        }, 3);
    }

    private function rules(User $merchant, string $environment, bool $uniqueReference = true): array
    {
        return [
            'amount' => ['required', 'numeric', 'min:1', 'max:100000', 'decimal:0,2'],
            'client_order_id' => [
                'required', 'string', 'max:64', 'regex:/^[A-Za-z0-9_\-]+$/',
                ...($uniqueReference ? [$this->uniqueReference($merchant, $environment)] : []),
            ],
            'payment_account_id' => [Rule::prohibitedIf($environment === Order::SANDBOX), 'nullable', 'integer'],
            'customer_name' => ['nullable', 'string', 'max:100'],
            'customer_email' => ['nullable', 'email', 'max:255'],
            'customer_mobile' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:50'],
            'redirect_url' => ['nullable', 'url:https', 'max:500'],
        ];
    }

    private function uniqueReference(User $merchant, string $environment): \Illuminate\Validation\Rules\Unique
    {
        return Rule::unique('orders')->where(fn ($query) => $query
            ->where('user_id', $merchant->id)->where('environment', $environment));
    }

    private function createOrder(User $merchant, string $environment, array $data): Order
    {
        // Validate redirect_url against the merchant's domain allowlist.
        if (! empty($data['redirect_url'])) {
            $this->validateRedirectUrl($merchant, $data['redirect_url']);
        }

        return $this->orders->create($merchant, $data, $environment);
    }

    private function createdOrderResponse(Order $order, int $status): JsonResponse
    {
        return response()->json(['success' => true, 'data' => $order->toApiArray()], $status);
    }

    /**
     * Accepts our order ID or the merchant's client_order_id.
     * Prioritizes exact order_no match before falling back to client_order_id.
     */
    public function show(Request $request, string $orderNo)
    {
        $environment = $request->attributes->get('payment_environment', Order::LIVE);
        $baseQuery = $request->user()->orders()->where('environment', $environment);

        $order = (clone $baseQuery)->where('order_no', $orderNo)->first()
            ?? (clone $baseQuery)->where('client_order_id', $orderNo)->firstOrFail();

        $order = $this->orders->check($order);

        return response()->json(['success' => true, 'data' => $order->toApiArray()]);
    }

    /**
     * Validate that the redirect URL's host is in the merchant's allowlist.
     *
     * @throws ValidationException
     */
    private function validateRedirectUrl(User $merchant, string $url): void
    {
        $allowed = $merchant->allowedRedirectDomains();

        if (empty($allowed)) {
            throw ValidationException::withMessages([
                'redirect_url' => 'Redirect URLs are not enabled for your account. Add allowed domains in Settings.',
            ]);
        }

        if (! $merchant->isRedirectUrlAllowed($url)) {
            throw ValidationException::withMessages([
                'redirect_url' => 'The redirect URL domain is not in your allowed domains list.',
            ]);
        }
    }
}
