<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Marvel\Database\Models\ProductSubscription;
use Marvel\Notifications\DigitalSubscriptionExpiringNotification;

class ExpireDigitalSubscriptions extends Command
{
    protected $signature = 'digital-subscriptions:expire';

    protected $description = 'Mark elapsed digital product subscriptions as expired';

    public function handle(): int
    {
        $warningBoundary = now()->addDays(max(1, (int) config('digital_products.expiry_warning_days', 3)));
        ProductSubscription::query()
            ->where('status', ProductSubscription::STATUS_ACTIVE)
            ->whereNull('expiry_warning_sent_at')
            ->where('expires_at', '>', now())
            ->where('expires_at', '<=', $warningBoundary)
            ->with(['user', 'product'])
            ->orderBy('id')
            ->chunkById(100, function ($subscriptions) {
                foreach ($subscriptions as $subscription) {
                    $marked = ProductSubscription::query()
                        ->whereKey($subscription->id)
                        ->whereNull('expiry_warning_sent_at')
                        ->update(['expiry_warning_sent_at' => now()]);
                    if ($marked && $subscription->user) {
                        $subscription->user->notify(new DigitalSubscriptionExpiringNotification(
                            (string) ($subscription->product?->name ?: 'Цифровая подписка'),
                            $subscription->expires_at->timezone(config('app.timezone'))->format('d.m.Y H:i')
                        ));
                    }
                }
            });

        $updated = ProductSubscription::query()
            ->whereNotNull('expires_at')
            ->where('expires_at', '<=', now())
            ->whereIn('status', [
                ProductSubscription::STATUS_PENDING_ACTIVATION,
                ProductSubscription::STATUS_ACTIVE,
                ProductSubscription::STATUS_SUSPENDED,
            ])
            ->update(['status' => ProductSubscription::STATUS_EXPIRED]);

        $this->info("Expired digital subscriptions: {$updated}");

        return self::SUCCESS;
    }
}
