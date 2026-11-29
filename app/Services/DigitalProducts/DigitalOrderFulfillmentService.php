<?php

namespace App\Services\DigitalProducts;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Enums\PaymentStatus;
use Marvel\Notifications\DigitalFulfillmentFailedNotification;
use Marvel\Notifications\DigitalSubscriptionReadyNotification;
use Throwable;

class DigitalOrderFulfillmentService
{
    public const STATUS_NOT_REQUIRED = 'not_required';
    public const STATUS_PROCESSING = 'processing';
    public const STATUS_FULFILLED = 'fulfilled';
    public const STATUS_FAILED = 'failed';

    /**
     * Marketplace orders duplicate items on a parent and its per-shop children.
     * Fulfill children only; a standalone order is fulfilled directly.
     */
    public function fulfillPaidOrderTree(Order $order): array
    {
        $order->loadMissing('children');
        $targets = $order->children->isNotEmpty() ? $order->children : collect([$order]);
        $results = [];

        foreach ($targets as $target) {
            $results[$target->id] = $this->fulfillPaidOrder($target->fresh());
        }

        return $results;
    }

    /**
     * Assign pooled digital inventory after a provider-confirmed payment.
     * The method is idempotent and deliberately does not activate subscriptions.
     */
    public function fulfillPaidOrder(Order $order): array
    {
        if ($order->payment_status !== PaymentStatus::SUCCESS) {
            return ['status' => self::STATUS_NOT_REQUIRED, 'assigned' => 0];
        }

        try {
            $result = DB::transaction(function () use ($order): array {
                /** @var Order $lockedOrder */
                $lockedOrder = Order::query()->withoutGlobalScopes()->lockForUpdate()->findOrFail($order->id);
                if ($lockedOrder->payment_status !== PaymentStatus::SUCCESS) {
                    return ['status' => self::STATUS_NOT_REQUIRED, 'assigned' => 0];
                }
                $items = $this->pooledItems($lockedOrder->id);

                if ($items->isEmpty()) {
                    return ['status' => self::STATUS_NOT_REQUIRED, 'assigned' => 0];
                }

                if ($lockedOrder->digital_fulfillment_status === self::STATUS_FULFILLED) {
                    return ['status' => self::STATUS_FULFILLED, 'assigned' => 0, 'idempotent' => true];
                }

                if (!$lockedOrder->customer_id) {
                    throw new DigitalFulfillmentException('buyer_missing', 'Для цифровой выдачи не указан покупатель.');
                }

                $email = DB::table('users')->where('id', $lockedOrder->customer_id)->value('email');
                $lockedOrder->forceFill([
                    'digital_fulfillment_status' => self::STATUS_PROCESSING,
                    'digital_fulfillment_error_code' => null,
                    'digital_fulfillment_error_message' => null,
                ])->save();

                $assigned = 0;
                $affectedProductIds = [];
                $createdSubscriptionIds = [];
                foreach ($items as $item) {
                    $affectedProductIds[(int) $item->product_id] = true;
                    $quantity = max(1, (int) $item->order_quantity);
                    for ($unit = 1; $unit <= $quantity; $unit++) {
                        $existing = ProductKey::query()
                            ->where('order_item_id', $item->order_item_id)
                            ->where('unit_index', $unit)
                            ->lockForUpdate()
                            ->first();

                        if ($existing) {
                            $subscription = $this->ensureSubscription($existing, $item, $lockedOrder, $email);
                            if ($subscription?->wasRecentlyCreated) {
                                $createdSubscriptionIds[] = $subscription->id;
                            }
                            continue;
                        }

                        $key = ProductKey::query()
                            ->where('product_id', $item->product_id)
                            ->when($item->variation_option_id, fn ($query) => $query->where(function ($nested) use ($item) {
                                $nested->whereNull('product_variant_id')
                                    ->orWhere('product_variant_id', $item->variation_option_id);
                            }))
                            ->where('status', ProductKey::STATUS_AVAILABLE)
                            ->whereNull('order_id')
                            ->orderBy('id')
                            ->lockForUpdate()
                            ->first();

                        if (!$key) {
                            throw new DigitalFulfillmentException(
                                'pool_exhausted',
                                "Нет свободного цифрового ключа для товара {$item->product_id}."
                            );
                        }

                        $key->forceFill([
                            'status' => ProductKey::STATUS_ASSIGNED,
                            'order_id' => $lockedOrder->id,
                            'order_item_id' => $item->order_item_id,
                            'unit_index' => $unit,
                            'product_variant_id' => $item->variation_option_id,
                            'sku_snapshot' => $item->sku,
                            'buyer_user_id' => $lockedOrder->customer_id,
                            'buyer_email_snapshot' => $email,
                            'assigned_at' => now(),
                            'used_by' => $lockedOrder->customer_id,
                            'used_at' => now(),
                        ])->save();

                        $subscription = $this->ensureSubscription($key, $item, $lockedOrder, $email);
                        if ($subscription?->wasRecentlyCreated) {
                            $createdSubscriptionIds[] = $subscription->id;
                        }
                        $assigned++;
                    }
                }

                $lockedOrder->forceFill([
                    'digital_fulfillment_status' => self::STATUS_FULFILLED,
                    'digital_fulfilled_at' => now(),
                    'digital_fulfillment_error_code' => null,
                    'digital_fulfillment_error_message' => null,
                ])->save();

                return [
                    'status' => self::STATUS_FULFILLED,
                    'assigned' => $assigned,
                    'affected_product_ids' => array_keys($affectedProductIds),
                    'created_subscription_ids' => $createdSubscriptionIds,
                ];
            }, 3);

            if ($result['status'] === self::STATUS_NOT_REQUIRED) {
                Order::query()->withoutGlobalScopes()->whereKey($order->id)->update([
                    'digital_fulfillment_status' => self::STATUS_NOT_REQUIRED,
                ]);
            }

            foreach ($result['affected_product_ids'] ?? [] as $productId) {
                app(DigitalInventoryService::class)->checkLowStock((int) $productId);
            }
            ProductSubscription::query()
                ->whereIn('id', $result['created_subscription_ids'] ?? [])
                ->with(['user', 'product'])
                ->get()
                ->each(function (ProductSubscription $subscription) {
                    $subscription->user?->notify(new DigitalSubscriptionReadyNotification(
                        (string) ($subscription->product?->name ?: 'Цифровая подписка')
                    ));
                });

            return $result;
        } catch (DigitalFulfillmentException $exception) {
            $this->markFailed($order->id, $exception->errorCode, $exception->getMessage());

            return [
                'status' => self::STATUS_FAILED,
                'assigned' => 0,
                'error_code' => $exception->errorCode,
            ];
        } catch (Throwable $exception) {
            report($exception);
            $this->markFailed($order->id, 'internal_error', 'Не удалось завершить цифровую выдачу.');

            return ['status' => self::STATUS_FAILED, 'assigned' => 0, 'error_code' => 'internal_error'];
        }
    }

    private function pooledItems(int $orderId)
    {
        return DB::table('order_product')
            ->join('products', 'products.id', '=', 'order_product.product_id')
            ->where('order_product.order_id', $orderId)
            ->whereNull('order_product.deleted_at')
            ->where('products.is_digital', true)
            ->whereIn('products.digital_product_type', ['key', 'subscription'])
            ->orderBy('order_product.id')
            ->get([
                'order_product.id as order_item_id',
                'order_product.product_id',
                'order_product.variation_option_id',
                'order_product.order_quantity',
                'products.digital_product_type',
                'products.sku',
            ]);
    }

    private function ensureSubscription(ProductKey $key, object $item, Order $order, ?string $email): ?ProductSubscription
    {
        if ($item->digital_product_type !== 'subscription') {
            return null;
        }

        $token = Str::random(64);
        return ProductSubscription::query()->firstOrCreate(
            ['product_key_id' => $key->id],
            [
                'user_id' => $order->customer_id,
                'product_id' => $item->product_id,
                'order_id' => $order->id,
                'order_item_id' => $item->order_item_id,
                'buyer_email_snapshot' => $email,
                'public_token' => $token,
                'public_token_hash' => hash('sha256', $token),
                'starts_at' => null,
                'activated_at' => null,
                'expires_at' => null,
                'status' => ProductSubscription::STATUS_PENDING_ACTIVATION,
                'activation_source' => null,
            ]
        );
    }

    private function markFailed(int $orderId, string $code, string $message): void
    {
        $firstFailure = Order::query()->withoutGlobalScopes()
            ->whereKey($orderId)
            ->whereNotIn('digital_fulfillment_status', [self::STATUS_FAILED, self::STATUS_FULFILLED])
            ->update([
                'digital_fulfillment_status' => self::STATUS_FAILED,
                'digital_fulfillment_error_code' => $code,
                'digital_fulfillment_error_message' => Str::limit($message, 1000, ''),
            ]);

        if ($firstFailure) {
            $failedOrder = Order::query()->withoutGlobalScopes()->with('shop.owner')->find($orderId);
            $failedOrder?->shop?->owner?->notify(new DigitalFulfillmentFailedNotification(
                $orderId,
                (string) ($failedOrder->tracking_number ?: "#{$orderId}"),
                $code
            ));
        }

        Log::error('Digital product fulfillment failed', [
            'order_id' => $orderId,
            'error_code' => $code,
        ]);
    }
}
