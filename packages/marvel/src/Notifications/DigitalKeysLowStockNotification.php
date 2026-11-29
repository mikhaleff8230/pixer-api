<?php

namespace Marvel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalKeysLowStockNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected int $productId,
        protected string $productName,
        protected string $shopSlug,
        protected int $available
    ) {
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        $message = $this->available === 0
            ? 'Свободные цифровые ключи закончились. Новые оплаты этого товара заблокированы.'
            : "В пуле осталось {$this->available} цифровых ключей.";

        return (new MailMessage)
            ->subject("SANCAN: заканчиваются ключи — {$this->productName}")
            ->greeting("Здравствуйте, {$notifiable->name}!")
            ->line($message)
            ->line("Товар: {$this->productName} (ID {$this->productId})")
            ->action('Открыть управление ключами', rtrim((string) config('shop.admin_url', config('app.url')), '/') . '/' . rawurlencode($this->shopSlug) . '/digital-products/keys')
            ->line('Уведомление повторится только после пополнения пула выше порога.');
    }

    public function toArray($notifiable): array
    {
        return [
            'product_id' => $this->productId,
            'available' => $this->available,
        ];
    }
}
