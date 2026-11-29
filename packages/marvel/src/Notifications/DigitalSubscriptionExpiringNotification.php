<?php

namespace Marvel\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class DigitalSubscriptionExpiringNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected string $productName, protected string $expiresAt)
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
            ->subject('SANCAN: срок подписки скоро закончится')
            ->greeting("Здравствуйте, {$notifiable->name}!")
            ->line("Срок доступа к «{$this->productName}» закончится {$this->expiresAt}.")
            ->action('Открыть мои подписки', rtrim((string) config('shop.shop_url'), '/') . '/subscriptions')
            ->line('Дата указана по подтверждённому сроку действующей подписки.');
    }
}
