<?php

namespace Marvel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalFulfillmentFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected int $orderId,
        protected string $trackingNumber,
        protected string $errorCode
    ) {
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('SANCAN: оплаченный заказ требует цифровой выдачи')
            ->greeting("Здравствуйте, {$notifiable->name}!")
            ->line("Оплаченный заказ {$this->trackingNumber} не получил цифровой доступ автоматически.")
            ->line("Код ошибки: {$this->errorCode}. Заказ сохранён и доступен для безопасного повтора выдачи.")
            ->action('Открыть заказы', rtrim((string) config('shop.admin_url', config('app.url')), '/') . '/orders')
            ->line("Внутренний ID заказа: {$this->orderId}.");
    }
}
