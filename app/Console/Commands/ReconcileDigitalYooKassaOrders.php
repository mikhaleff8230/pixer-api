<?php

namespace App\Console\Commands;

use App\Services\DigitalProducts\DigitalInventoryService;
use App\Services\DigitalProducts\DigitalOrderFulfillmentService;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Marvel\Database\Models\Order;
use Marvel\Enums\OrderStatus;
use Marvel\Enums\PaymentGatewayType;
use Marvel\Enums\PaymentStatus;
use Marvel\Payments\YooKassa;

class ReconcileDigitalYooKassaOrders extends Command
{
    protected $signature = 'digital-orders:reconcile-yookassa {--dry-run : Verify payments without updating orders}';

    protected $description = 'Verify pending marketplace payments for orders containing digital keys or subscriptions';

    public function handle(YooKassa $gateway, DigitalInventoryService $inventory): int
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

        $failed = Order::query()->withoutGlobalScope('order')->withoutEagerLoads()
            ->whereNotNull('customer_id')->where('payment_status', PaymentStatus::SUCCESS)
            ->whereNotIn('order_status', [OrderStatus::CANCELLED, OrderStatus::REFUNDED, OrderStatus::FAILED])
            ->whereIn('digital_fulfillment_status', [
                DigitalOrderFulfillmentService::STATUS_FAILED,
                DigitalOrderFulfillmentService::STATUS_NOT_REQUIRED,
            ])
            ->whereDoesntHave('children')->whereHas('products', $hasPool)
            ->whereExists(function ($query) {
                $query->selectRaw('1')->from('payment_intents')
                    ->whereRaw('payment_intents.order_id = COALESCE(orders.parent_id, orders.id)')
                    ->where('payment_intents.payment_gateway', PaymentGatewayType::YOOKASSA)
                    ->whereNull('payment_intents.deleted_at');
            });

        foreach ($failed->lazyById(25) as $order) {
            $counter = 'digital-fulfillment-recovery-attempts:' . $order->id;
            $attempt = (int) Cache::get($counter, 0);
            if ($attempt >= 8) {
                continue;
            }
            try {
                $inventory->assertAvailable($order->products->map(fn ($product) => [
                    'product_id' => $product->id,
                    'order_quantity' => $product->pivot->order_quantity,
                ]));
            } catch (ValidationException) {
                continue;
            }
            if (!$dryRun && !Cache::add($counter . ':cooldown', true, now()->addMinutes(5))) {
                continue;
            }

            $checked++;
            try {
                if (!$dryRun) {
                    Cache::put($counter, ++$attempt, now()->addDays(30));
                }
                $recovered = $gateway->retryVerifiedFulfillment($order, $dryRun);
                $confirmed += (int) $recovered;
                if (!$dryRun) {
                    Log::info('Digital fulfillment automatic recovery checked', [
                        'order_id' => $order->id, 'attempt' => $attempt, 'fulfilled' => $recovered,
                        'error_code' => $order->fresh()?->digital_fulfillment_error_code,
                    ]);
                }
            } catch (\Throwable $error) {
                $errors++;
                Log::warning('Digital fulfillment automatic recovery failed', [
                    'order_id' => $order->id, 'attempt' => $attempt, 'exception' => get_class($error),
                ]);
            }
        }

        if ($checked > 0 || $dryRun) {
            $this->info("Checked: {$checked}. Confirmed: {$confirmed}. Errors: {$errors}.");
        }

        return $errors ? self::FAILURE : self::SUCCESS;
    }
}
