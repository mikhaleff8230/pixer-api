<?php

namespace Marvel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalSubscriptionReissuedNotification extends Notification implements ShouldQueue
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
            ->subject('SANCAN: доступ успешно перевыпущен')
            ->greeting("Здравствуйте, {$notifiable->name}!")
            ->line("Доступ к «{$this->productName}» безопасно перевыпущен.")
            ->line('Ваша постоянная ссылка SANCAN не изменилась. Обновите профиль в приложении, чтобы получить новую конфигурацию.')
            ->action('Открыть мои подписки', rtrim((string) config('shop.shop_url'), '/') . '/subscriptions');
    }
}
