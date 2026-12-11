<?php

namespace Charchy\Send\Laravel\Tests\Fixtures;

use Charchy\Send\Laravel\Mail\CharchyHeaders;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Symfony\Component\Mime\Email;

class WelcomeNotification extends Notification
{
    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject('Welcome to My App')
            ->greeting('Welcome!')
            ->line('Thanks for signing up.')
            ->action('Open the dashboard', 'https://myapp.example/dashboard')
            ->metadata('type', 'welcome')
            ->withSymfonyMessage(fn (Email $message) => CharchyHeaders::apply($message, idempotencyKey: 'welcome/user-1'));
    }
}
