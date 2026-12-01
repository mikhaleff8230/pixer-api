<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Marvel\Database\Models\Order;
use Marvel\Enums\OrderStatus;
use Marvel\Enums\PaymentGatewayType;
use Marvel\Enums\PaymentStatus;
use Marvel\Payments\YooKassa;

class ReconcileDigitalYooKassaOrders extends Command
{
    protected $signature = 'digital-orders:reconcile-yookassa {--dry-run : Verify payments without updating orders}';

    protected $description = 'Verify pending marketplace payments for orders containing digital keys or subscriptions';

    public function handle(YooKassa $gateway): int
    {
        $hasPool = static fn (Builder $query) => $query->where('products.is_digital', true)
            ->whereIn('products.digital_product_type', ['key', 'subscription']);

        $checked = $confirmed = $errors = 0;
        $dryRun = (bool) $this->option('dry-run');
        $orders = Order::query()->withoutGlobalScope('order')->withoutEagerLoads()
            ->whereNull('parent_id')->whereNotNull('customer_id')
            ->where('payment_gateway', PaymentGatewayType::YOOKASSA)
            ->whereIn('payment_status', [PaymentStatus::PENDING, PaymentStatus::PROCESSING])
            ->whereNotIn('order_status', [OrderStatus::CANCELLED, OrderStatus::REFUNDED, OrderStatus::FAILED])
            ->whereBetween('orders.created_at', [now()->subDays(2), now()->subMinute()])
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('payment_intents')
                    ->whereColumn('payment_intents.order_id', 'orders.id')
                    ->where('payment_intents.payment_gateway', PaymentGatewayType::YOOKASSA);
            })
            ->where(fn (Builder $query) => $query->whereHas('products', $hasPool)
                ->orWhereHas('children.products', $hasPool));

        foreach ($orders->lazyById(25) as $order) {
            $checked++;
            try {
                $confirmed += (int) $gateway->reconcilePendingOrder($order, $dryRun);
            } catch (\Throwable $error) {
                $errors++;
                Log::warning('Digital order payment reconciliation failed', [
                    'order_id' => $order->id,
                    'exception' => get_class($error),
                ]);
            }
        }

        if ($checked > 0 || $dryRun) {
            $this->info("Checked: {$checked}. Confirmed: {$confirmed}. Errors: {$errors}.");
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
