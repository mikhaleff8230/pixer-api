<?php

namespace App\Services\DigitalProducts\Handlers;

use App\Services\DigitalProducts\Contracts\DigitalProductHandlerInterface;
use Marvel\Database\Models\Product;
use Marvel\Database\Models\ProductSubscription;

class SubscriptionProductHandler implements DigitalProductHandlerInterface
{
    public function handle(Product $product, int $userId): array
    {
        $subscription = ProductSubscription::query()
            ->where('user_id', $userId)
            ->where('product_id', $product->id)
            ->latest('id')
            ->firstOrFail();

        return [
            'type' => 'subscription',
            'payload' => [
                'status' => $subscription->status,
                'public_url' => $subscription->public_token
                    ? rtrim((string) config('digital_products.public_subscription_base_url'), '/') . route('digital-subscriptions.public', ['token' => $subscription->public_token], false)
                    : null,
                'expires_at' => $subscription->expires_at?->toIso8601String(),
                'starts_at' => $subscription->starts_at?->toIso8601String(),
            ],
        ];
    }
}
