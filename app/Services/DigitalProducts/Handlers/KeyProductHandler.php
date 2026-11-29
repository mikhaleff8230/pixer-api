<?php

namespace App\Services\DigitalProducts\Handlers;

use App\Services\DigitalProducts\Contracts\DigitalProductHandlerInterface;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductKey;

class KeyProductHandler implements DigitalProductHandlerInterface
{
    public function handle(Product $product, int $userId): array
    {
        $key = ProductKey::where('product_id', $product->id)
            ->where('status', ProductKey::STATUS_ASSIGNED)
            ->where(function ($query) use ($userId) {
                $query->where('buyer_user_id', $userId)->orWhere('used_by', $userId);
            })
            ->latest('assigned_at')
            ->firstOrFail();

        return [
            'type' => 'key',
            'payload' => [
                'license_key' => $key->key,
            ],
        ];
    }
}
