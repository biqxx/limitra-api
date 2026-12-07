<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class WelcomeEmailNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function viaQueues(): array
    {
        return ['mail' => 'notifications'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', 'https://limitra.com.ng'), '/');
        $name = $notifiable->username ?: 'there';

        return (new MailMessage)
            ->subject('Welcome to Limitra!')
            ->greeting("Welcome to Limitra, {$name}!")
            ->line('Your email address has been verified and your Limitra account is ready.')
            ->line('Explore curated global products, creator microstores, and fast nationwide delivery across Nigeria.')
            ->action('Start Shopping', $frontendUrl.'/shop/all')
            ->line('If you ever need help with an order, reply via our Help Centre anytime.');
    }
}
