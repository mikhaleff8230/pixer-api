<?php

namespace App\Console\Commands;

use App\Services\DigitalProducts\DigitalOrderFulfillmentService;
use Illuminate\Console\Command;
use Marvel\Database\Models\Order;
use Marvel\Enums\OrderStatus;
use Marvel\Enums\PaymentStatus;

class RetryDigitalOrderFulfillment extends Command
{
    protected $signature = 'digital-orders:retry {order-id : ID заказа с ошибкой выдачи}';

    protected $description = 'Retry digital fulfillment for an already paid order with a recorded fulfillment failure';

    public function handle(DigitalOrderFulfillmentService $fulfillment): int
    {
        $id = (string) $this->argument('order-id');
        if (!ctype_digit($id)) {
            $this->error('Укажите числовой ID заказа.');
            return self::FAILURE;
        }

        $order = Order::query()->withoutGlobalScopes()->find($id);
        if (!$order
            || $order->payment_status !== PaymentStatus::SUCCESS
            || in_array($order->order_status, [OrderStatus::CANCELLED, OrderStatus::REFUNDED], true)
            || in_array($order->parent_order?->order_status, [OrderStatus::CANCELLED, OrderStatus::REFUNDED], true)
            || $order->digital_fulfillment_status !== DigitalOrderFulfillmentService::STATUS_FAILED
            || $order->children()->exists()) {
            $this->error('Повтор доступен для оплаченного заказа с ошибкой выдачи. Для составного заказа укажите ID дочернего заказа.');
            return self::FAILURE;
        }

        $result = $fulfillment->fulfillPaidOrder($order);
        if ($result['status'] !== DigitalOrderFulfillmentService::STATUS_FULFILLED) {
            $this->error('Выдача не завершена. Проверьте состояние заказа и остаток пула.');
            return self::FAILURE;
        }

        $this->info('Цифровая выдача завершена.');
        return self::SUCCESS;
    }
}
