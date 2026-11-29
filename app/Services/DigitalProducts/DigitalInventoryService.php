<?php

namespace App\Services\DigitalProducts;

use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\ProductKey;
use Marvel\Database\Models\Product;
use Marvel\Notifications\DigitalKeysLowStockNotification;

class DigitalInventoryService
{
    /**
     * Pre-payment guard. Final consistency is still enforced by the fulfillment transaction.
     */
    public function assertAvailable(iterable $orderProducts): void
    {
        $requested = [];
        foreach ($orderProducts as $item) {
            $productId = (int) ($item['product_id'] ?? 0);
            if ($productId < 1) {
                continue;
            }
            $requested[$productId] = ($requested[$productId] ?? 0) + max(1, (int) ($item['order_quantity'] ?? 1));
        }

        if ($requested === []) {
            return;
        }

        $pooledProducts = Product::query()
            ->whereIn('id', array_keys($requested))
            ->where('is_digital', true)
            ->whereIn('digital_product_type', ['key', 'subscription'])
            ->get(['id', 'subscription_data']);

        foreach ($pooledProducts as $product) {
            $productId = (int) $product->id;
            if (($product->subscription_data['free_trial_enabled'] ?? false) === true) {
                throw ValidationException::withMessages(['products' => 'Бесплатный тариф оформляется отдельно от оплаты.']);
            }
            $available = ProductKey::query()
                ->where('product_id', $productId)
                ->where('status', ProductKey::STATUS_AVAILABLE)
                ->whereNull('order_id')
                ->count();

            if ($available < $requested[$productId]) {
                throw ValidationException::withMessages([
                    'products' => [
                        "Недостаточно цифровых ключей для товара {$productId}: доступно {$available}, требуется {$requested[$productId]}.",
                    ],
                ]);
            }
        }
    }

    public function checkLowStock(int $productId): void
    {
        $product = Product::query()->with('shop.owner')->find($productId);
        if (!$product || !(bool) $product->is_digital || !in_array($product->digital_product_type, ['key', 'subscription'], true)) {
            return;
        }

        $available = ProductKey::query()
            ->where('product_id', $productId)
            ->where('status', ProductKey::STATUS_AVAILABLE)
            ->whereNull('order_id')
            ->count();
        $threshold = max(0, (int) config('digital_products.low_stock_threshold', 15));

        if ($available > $threshold) {
            if ($product->digital_low_stock_notified_at) {
                Product::query()->whereKey($productId)->update(['digital_low_stock_notified_at' => null]);
            }
            return;
        }

        $marked = Product::query()
            ->whereKey($productId)
            ->whereNull('digital_low_stock_notified_at')
            ->update(['digital_low_stock_notified_at' => now()]);
        if ($marked && $product->shop?->owner) {
            $product->shop->owner->notify(new DigitalKeysLowStockNotification(
                (int) $product->id,
                (string) $product->name,
                (string) $product->shop->slug,
                $available
            ));
        }
    }
}
