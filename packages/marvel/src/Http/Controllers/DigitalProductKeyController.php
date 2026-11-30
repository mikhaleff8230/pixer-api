<?php

namespace Marvel\Http\Controllers;

use App\Services\DigitalProducts\DigitalKeyImportService;
use App\Services\DigitalProducts\DigitalKeyReissueService;
use App\Services\DigitalProducts\SubscriptionUpstream;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Marvel\Database\Models\DigitalKeyReissue;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Database\Repositories\ProductRepository;

class DigitalProductKeyController extends CoreController
{
    public function __construct(
        protected ProductRepository $products,
        protected DigitalKeyImportService $importer,
        protected DigitalKeyReissueService $reissues,
    ) {
    }

    public function preview(Request $request): JsonResponse
    {
        [$product, $validated] = $this->validatedRequest($request);
        $result = $this->importer->preview(
            $product,
            $validated['payload'],
            $validated['provider'],
            $validated['server_id'] ?? null,
            $validated['panel_id'] ?? null,
            $validated,
        );

        $response = $this->responsePayload($product, $result, false);
        if (($validated['check_first'] ?? false) && $result['errors'] === [] && isset($result['rows'][0])) {
            try {
                $upstream = app(SubscriptionUpstream::class)->get($result['rows'][0]['url']);
                $response['first_url_reachable'] = $upstream?->successful() && trim($upstream->body()) !== '';
            } catch (\Throwable) {
                $response['first_url_reachable'] = false;
            }
        }

        return response()->json($response);
    }

    public function import(Request $request): JsonResponse
    {
        [$product, $validated] = $this->validatedRequest($request);
        $result = $this->importer->import(
            $product,
            $validated['payload'],
            $validated['provider'],
            $validated['server_id'] ?? null,
            $validated['panel_id'] ?? null,
            $validated,
        );

        $status = $result['committed'] ? 201 : 422;
        return response()->json($this->responsePayload($product, $result, true), $status);
    }

    public function stats(Request $request, int $product): JsonResponse
    {
        $model = Product::query()->with('shop')->findOrFail($product);
        $this->ensureCanManage($request, $model);

        $from = $request->date('from')?->startOfDay() ?? now()->startOfMonth();
        $to = $request->date('to')?->endOfDay() ?? now()->endOfDay();
        $subscriptionQuery = ProductSubscription::query()->where('product_id', $model->id);
        $paidSales = DB::table('order_product')
            ->join('orders', 'orders.id', '=', 'order_product.order_id')
            ->where('order_product.product_id', $model->id)
            ->where('orders.payment_status', 'payment-success')
            // Marketplace parents duplicate the same items held by their shop
            // children. Count children, or standalone parents without children.
            ->where(function ($query) {
                $query->whereNotNull('orders.parent_id')
                    ->orWhereNotExists(function ($children) {
                        $children->selectRaw('1')
                            ->from('orders as child_orders')
                            ->whereColumn('child_orders.parent_id', 'orders.id');
                    });
            })
            ->whereBetween('orders.created_at', [$from, $to]);

        return response()->json([
            'product_id' => $model->id,
            'total' => $model->productKeys()->count(),
            'available' => $model->productKeys()->where('status', ProductKey::STATUS_AVAILABLE)->count(),
            'assigned' => $model->productKeys()->where('status', ProductKey::STATUS_ASSIGNED)->count(),
            'revoked' => $model->productKeys()->where('status', ProductKey::STATUS_REVOKED)->count(),
            'active_subscriptions' => (clone $subscriptionQuery)->where('status', ProductSubscription::STATUS_ACTIVE)->count(),
            'expired_subscriptions' => (clone $subscriptionQuery)->where('status', ProductSubscription::STATUS_EXPIRED)->count(),
            'attention_required' => (clone $subscriptionQuery)->whereIn('status', [
                ProductSubscription::STATUS_PENDING_ACTIVATION,
                ProductSubscription::STATUS_SUSPENDED,
            ])->count(),
            'sales_today' => ProductKey::query()->where('product_id', $model->id)->whereDate('assigned_at', today())->count(),
            'revenue' => (float) (clone $paidSales)->sum('order_product.subtotal'),
            'fulfillment_errors' => DB::table('orders')
                ->join('order_product', 'order_product.order_id', '=', 'orders.id')
                ->where('order_product.product_id', $model->id)
                ->where('orders.digital_fulfillment_status', 'failed')
                ->distinct('orders.id')
                ->count('orders.id'),
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
        ]);
    }

    public function inventory(Request $request, int $product): JsonResponse
    {
        $model = Product::query()->with('shop')->findOrFail($product);
        $this->ensureCanManage($request, $model);

        $query = ProductKey::query()
            ->where('product_id', $model->id)
            ->with([
                'order:id,tracking_number',
                'subscription.reissues' => fn ($query) => $query->latest('id'),
            ])
            ->orderByDesc('id');
        if ($request->filled('status')) {
            $query->where('status', (string) $request->string('status'));
        }
        if ($request->filled('search')) {
            $search = '%' . addcslashes(trim((string) $request->string('search')), '%_') . '%';
            $query->where(function ($nested) use ($search) {
                $nested->where('client_uid', 'like', $search)
                    ->orWhere('buyer_email_snapshot', 'like', $search)
                    ->orWhereHas('order', fn ($order) => $order->where('tracking_number', 'like', $search));
            });
        }

        $paginator = $query->paginate(min(100, max(1, $request->integer('limit', 25))));
        $paginator->getCollection()->transform(fn (ProductKey $key) => [
            'id' => $key->id,
            'status' => $key->status,
            'provider' => $key->provider,
            'panel_id' => $key->panel_id,
            'server_id' => $key->server_id,
            'client_uid' => $key->client_uid,
            'sync_status' => $key->sync_status,
            'buyer_email' => $key->buyer_email_snapshot,
            'assigned_at' => $key->assigned_at?->toIso8601String(),
            'activated_at' => $key->activated_at?->toIso8601String(),
            'expires_at' => $key->expires_at?->toIso8601String(),
            'order' => $key->order ? [
                'id' => $key->order->id,
                'tracking_number' => $key->order->tracking_number,
            ] : null,
            'subscription' => $key->subscription ? [
                'id' => $key->subscription->id,
                'status' => $key->subscription->status,
                'reissues' => $key->subscription->reissues->map(fn (DigitalKeyReissue $reissue) => $this->reissuePayload($reissue))->values(),
            ] : null,
        ]);

        return response()->json($paginator);
    }

    public function prepareReissue(Request $request, int $subscription): JsonResponse
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:191'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $model = ProductSubscription::query()->with('product.shop')->findOrFail($subscription);
        $this->ensureCanManage($request, $model->product);

        $reissue = $this->reissues->prepare(
            $model,
            (int) $request->user()->id,
            $validated['reason'],
            $validated['notes'] ?? null,
        );

        return response()->json($this->reissuePayload($reissue), 201);
    }

    public function confirmReissue(Request $request, int $reissue): JsonResponse
    {
        $validated = $request->validate([
            'revocation_confirmed' => ['required', 'accepted'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ]);
        $model = DigitalKeyReissue::query()->with('subscription.product.shop')->findOrFail($reissue);
        $this->ensureCanManage($request, $model->subscription->product);

        return response()->json($this->reissuePayload($this->reissues->confirm(
            $model,
            (int) $request->user()->id,
            $validated['notes'] ?? null,
        )));
    }

    public function cancelReissue(Request $request, int $reissue): JsonResponse
    {
        $validated = $request->validate(['notes' => ['nullable', 'string', 'max:2000']]);
        $model = DigitalKeyReissue::query()->with('subscription.product.shop')->findOrFail($reissue);
        $this->ensureCanManage($request, $model->subscription->product);

        return response()->json($this->reissuePayload($this->reissues->cancel(
            $model,
            (int) $request->user()->id,
            $validated['notes'] ?? null,
        )));
    }

    public function confirmTrialKeyLimits(Request $request, int $key): JsonResponse
    {
        abort_unless($request->user()->hasPermissionTo(\Marvel\Enums\Permission::SUPER_ADMIN), 403);
        $request->validate([
            'traffic_and_device_limits_tested' => ['required', 'accepted'],
        ]);

        DB::transaction(function () use ($request, $key) {
            $entry = ProductKey::query()->with('product')->lockForUpdate()->findOrFail($key);
            abort_unless(
                $entry->status === ProductKey::STATUS_AVAILABLE
                && ($entry->product?->subscription_data['free_trial_enabled'] ?? false) === true
                && $entry->provider === '3x-ui'
                && filled($entry->server_id) && filled($entry->client_uid) && filled($entry->subscription_url_hash),
                409
            );
            $entry->forceFill([
                'traffic_limit_bytes' => 1073741824,
                'device_limit' => 1,
                'server_limits_verified_at' => now(),
                'server_limits_verified_by' => $request->user()->id,
            ])->save();
        }, 3);

        return response()->json(['key_id' => $key, 'limits_confirmed' => true]);
    }

    public function confirmProviderDates(Request $request, int $subscription): JsonResponse
    {
        $data = $request->validate([
            'client_uid' => ['required', 'string'],
            'activated_at' => ['required', 'date', 'before_or_equal:now'],
            'expires_at' => ['required', 'date', 'after:activated_at'],
            'provider_confirmed' => ['required', 'accepted'],
        ]);
        $model = ProductSubscription::query()->with('product.shop')->findOrFail($subscription);
        $this->ensureCanManage($request, $model->product);

        DB::transaction(function () use ($data, $subscription) {
            $entry = ProductSubscription::query()->lockForUpdate()->findOrFail($subscription);
            abort_unless(in_array($entry->status, [
                ProductSubscription::STATUS_PENDING_ACTIVATION,
                ProductSubscription::STATUS_ACTIVE,
                ProductSubscription::STATUS_EXPIRED,
            ], true), 409);
            $key = ProductKey::query()->lockForUpdate()->findOrFail($entry->product_key_id);
            abort_unless($key->status === ProductKey::STATUS_ASSIGNED && $key->client_uid === $data['client_uid'], 409);
            $starts = Carbon::parse($data['activated_at']);
            $expires = Carbon::parse($data['expires_at']);
            $entry->forceFill([
                'status' => $expires->isPast() ? ProductSubscription::STATUS_EXPIRED : ProductSubscription::STATUS_ACTIVE,
                'starts_at' => $starts,
                'activated_at' => $starts,
                'expiry_warning_sent_at' => $entry->expires_at?->equalTo($expires) ? $entry->expiry_warning_sent_at : null,
                'expires_at' => $expires,
                'activation_source' => 'operator_verified_provider',
            ])->save();
            $key->forceFill(['activated_at' => $starts, 'expires_at' => $expires])->save();
        }, 3);
        Log::info('Digital subscription provider dates recorded', [
            'subscription_id' => $subscription, 'actor_id' => $request->user()->id,
        ]);

        return response()->json(['status' => $model->fresh()->status]);
    }

    public function rotatePublicToken(Request $request, int $subscription): JsonResponse
    {
        $model = ProductSubscription::query()->with('product.shop')->findOrFail($subscription);
        $this->ensureCanManage($request, $model->product);

        abort_if(in_array($model->status, [
            ProductSubscription::STATUS_REVOKED,
            ProductSubscription::STATUS_CANCELLED,
        ], true), 422, 'Для отозванной или отменённой подписки нельзя обновить ссылку.');

        $token = Str::random(64);
        $model->forceFill([
            'public_token' => $token,
            'public_token_hash' => hash('sha256', $token),
        ])->save();

        return response()->json([
            'subscription_id' => $model->id,
            'rotated_at' => now()->toIso8601String(),
        ]);
    }

    private function validatedRequest(Request $request): array
    {
        $validated = $request->validate([
            'product_id' => ['required', 'integer', 'exists:products,id'],
            'provider' => ['required', 'string', 'max:64', Rule::in(['3x-ui', 'manual', 'xray'])],
            'server_id' => ['nullable', 'string', 'max:191'],
            'panel_id' => ['nullable', 'string', 'max:191'],
            'payload' => ['required', 'string', 'max:1048576'],
            'mode' => ['nullable', Rule::in(['json', 'links', 'pairs'])],
            'group' => ['nullable', 'string', 'max:191'],
            'url_template' => ['nullable', 'string', 'max:2048'],
            'check_first' => ['nullable', 'boolean'],
        ]);

        $product = Product::query()->with('shop')->findOrFail($validated['product_id']);
        $this->ensureCanManage($request, $product);

        abort_unless((bool) $product->is_digital, 422, 'Выбранный товар не является цифровым.');
        abort_unless(in_array($product->digital_product_type, ['key', 'subscription'], true), 422, 'Для товара не настроена выдача из пула ключей.');

        return [$product, $validated];
    }

    private function ensureCanManage(Request $request, Product $product): void
    {
        abort_unless($this->products->hasPermission($request->user(), $product->shop_id), 403, 'Нет доступа к ключам этого продавца.');
    }

    private function responsePayload(Product $product, array $result, bool $includeCommit): array
    {
        $payload = [
            'product_id' => $product->id,
            'product_name' => $product->name,
            'found' => $result['found'],
            'groups' => $result['groups'],
            'group' => $result['group'],
            'valid' => count($result['rows']),
            'duplicates_in_batch' => $result['duplicates_in_batch'],
            'duplicates_in_database' => $result['duplicates_in_database'],
            'duplicate_rows' => $result['duplicate_rows'],
            'errors' => $result['errors'],
            'preview' => array_map(fn (array $row) => [
                'line' => $row['line'],
                'url_host' => $row['url_host'],
                'client_uid' => $row['client_uid'] === null ? null : '…' . substr($row['client_uid'], -6),
                'metadata' => $row['metadata'],
            ], $result['rows']),
            'available_total' => $product->productKeys()->where('status', ProductKey::STATUS_AVAILABLE)->count(),
        ];

        if ($includeCommit) {
            $payload['imported'] = $result['imported'];
            $payload['committed'] = $result['committed'];
            $payload['available_total'] = $product->productKeys()->where('status', ProductKey::STATUS_AVAILABLE)->count();
        }

        return $payload;
    }

    private function reissuePayload(DigitalKeyReissue $reissue): array
    {
        $reissue->loadMissing(['oldKey', 'newKey', 'requestedBy', 'completedBy']);

        return [
            'id' => $reissue->id,
            'subscription_id' => $reissue->subscription_id,
            'status' => $reissue->status,
            'reason' => $reissue->reason,
            'notes' => $reissue->notes,
            'old_key' => $reissue->oldKey ? ['id' => $reissue->oldKey->id, 'client_uid' => $reissue->oldKey->client_uid] : null,
            'new_key' => $reissue->newKey ? ['id' => $reissue->newKey->id, 'client_uid' => $reissue->newKey->client_uid] : null,
            'requested_by' => $reissue->requestedBy ? ['id' => $reissue->requestedBy->id, 'name' => $reissue->requestedBy->name] : null,
            'completed_by' => $reissue->completedBy ? ['id' => $reissue->completedBy->id, 'name' => $reissue->completedBy->name] : null,
            'revocation_confirmed_at' => $reissue->revocation_confirmed_at?->toIso8601String(),
            'completed_at' => $reissue->completed_at?->toIso8601String(),
            'created_at' => $reissue->created_at?->toIso8601String(),
        ];
    }
}
