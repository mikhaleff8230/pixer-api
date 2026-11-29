<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Marvel\Database\Models\Order;
use Marvel\Database\Models\OrderedFile;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\Purchase;
use Marvel\Enums\PaymentStatus;

class DigitalAccessGrantService
{
    /**
     * @return array{granted: bool, via?: string, reason?: string}
     */
    public function grant(int $userId, int $productId, ?string $trackingNumber): array
    {
        if (Purchase::where('user_id', $userId)->where('product_id', $productId)->exists()) {
            return ['granted' => true, 'via' => 'purchase', 'reason' => null];
        }

        if (!$trackingNumber) {
            return ['granted' => false, 'reason' => 'no_tracking_and_no_purchase'];
        }

        $order = $this->findOrderForDigitalAccess($userId, $trackingNumber);

        if ($order && $this->orderContainsProduct($order, $productId)) {
            $this->ensurePurchaseAndOrderedFile($order, $userId, $productId);
            return ['granted' => true, 'via' => 'order', 'reason' => null];
        }

        if ($this->hasOrderedFileEntitlement($userId, $productId, $trackingNumber)) {
            $orderForPurchase = $order
                ?? Order::where('tracking_number', $trackingNumber)
                    ->where('customer_id', $userId)
                    ->first();

            if ($orderForPurchase) {
                $this->ensurePurchaseAndOrderedFile($orderForPurchase, $userId, $productId);
            } else {
                Log::warning('digital_access.ordered_file_without_order_row', [
                    'user_id' => $userId,
                    'product_id' => $productId,
                    'tracking_number' => $trackingNumber,
                ]);
            }

            return ['granted' => true, 'via' => 'ordered_file', 'reason' => null];
        }

        return ['granted' => false, 'reason' => 'no_proof_of_purchase'];
    }

    /** Заказ по tracking_number принадлежит пользователю и подтверждён платёжным провайдером. */
    private function findOrderForDigitalAccess(int $userId, string $trackingNumber): ?Order
    {
        return Order::where('tracking_number', $trackingNumber)
            ->where('customer_id', $userId)
            ->where('payment_status', PaymentStatus::SUCCESS)
            ->with(['products.digital_file', 'children.products.digital_file', 'parent_order.products.digital_file'])
            ->first();
    }

    public function ensurePurchaseAndOrderedFile(Order $order, int $userId, int $productId): void
    {
        if ((int) $order->customer_id !== $userId || $order->payment_status !== PaymentStatus::SUCCESS) {
            return;
        }

        Purchase::firstOrCreate([
            'user_id' => $userId,
            'product_id' => $productId,
            'order_id' => $order->id,
        ]);

        $product = Product::with('digital_file')->find($productId);
        if ($product?->digital_file?->id) {
            OrderedFile::firstOrCreate([
                'tracking_number' => $order->tracking_number,
                'customer_id' => $userId,
                'digital_file_id' => $product->digital_file->id,
            ], [
                'purchase_key' => Str::random(16),
            ]);
        }
    }

    public function orderContainsProduct(Order $order, int $productId): bool
    {
        $requestedProduct = Product::with('digital_file')->find($productId);
        $requestedDigitalFileId = $requestedProduct?->digital_file?->id;

        $containsDirect = $order->products->contains(function ($p) use ($productId, $requestedDigitalFileId) {
            if ((int) $p->id === (int) $productId) {
                return true;
            }
            if ($requestedDigitalFileId && (int) ($p->digital_file?->id ?? 0) === (int) $requestedDigitalFileId) {
                return true;
            }
            return false;
        });
        if ($containsDirect) {
            return true;
        }

        foreach ($order->children as $child) {
            $containsInChild = $child->products->contains(function ($p) use ($productId, $requestedDigitalFileId) {
                if ((int) $p->id === (int) $productId) {
                    return true;
                }
                if ($requestedDigitalFileId && (int) ($p->digital_file?->id ?? 0) === (int) $requestedDigitalFileId) {
                    return true;
                }
                return false;
            });
            if ($containsInChild) {
                return true;
            }
        }

        if ($order->parent_order) {
            $containsInParent = $order->parent_order->products->contains(function ($p) use ($productId, $requestedDigitalFileId) {
                if ((int) $p->id === (int) $productId) {
                    return true;
                }
                if ($requestedDigitalFileId && (int) ($p->digital_file?->id ?? 0) === (int) $requestedDigitalFileId) {
                    return true;
                }
                return false;
            });
            if ($containsInParent) {
                return true;
            }
        }

        return false;
    }

    public function hasOrderedFileEntitlement(int $userId, int $productId, string $trackingNumber): bool
    {
        $product = Product::with('digital_file')->find($productId);
        $digitalFileId = $product?->digital_file?->id;

        $paidOrderExists = Order::query()
            ->where('tracking_number', $trackingNumber)
            ->where('customer_id', $userId)
            ->where('payment_status', PaymentStatus::SUCCESS)
            ->exists();
        if (!$paidOrderExists) {
            return false;
        }

        return OrderedFile::where('tracking_number', $trackingNumber)
            ->where('customer_id', $userId)
            ->where(function ($q) use ($digitalFileId, $productId) {
                if ($digitalFileId) {
                    $q->where('digital_file_id', $digitalFileId);
                }
                $q->orWhere('digital_file_id', $productId);
            })
            ->exists();
    }
}
