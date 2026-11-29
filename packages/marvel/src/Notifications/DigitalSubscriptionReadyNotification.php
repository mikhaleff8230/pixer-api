<?php

namespace Marvel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalSubscriptionReadyNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected string $productName)
    {
        $this->afterCommit();
    }

    public function via($notifiable): array
    {
        return ['mail'];
    }

    public function toMail($notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('SANCAN: цифровая подписка готова')
            ->greeting("Здравствуйте, {$notifiable->name}!")
            ->line("Подписка «{$this->productName}» подготовлена после успешной оплаты.")
            ->line('Срок доступа начнётся только после подтверждённой активации, если это предусмотрено тарифом.')
            ->action('Открыть мои подписки', rtrim((string) config('shop.shop_url'), '/') . '/subscriptions')
            ->line('Никому не передавайте персональную ссылку подписки.');
    }
}
