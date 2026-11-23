<?php

namespace Lanyard\Directory\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "You were invited to <app>", sent by the IdP for a client (the directory API). */
final class DirectoryInvitation extends Notification
{
    public function __construct(
        public readonly string $clientName,
        public readonly string $url,
        public readonly bool $hasAccount,
    ) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject("You were invited to {$this->clientName}")
            ->line("Someone invited you to {$this->clientName}.");

        return $this->hasAccount
            ? $message->line('Sign in with your account to accept.')->action('Accept the invitation', $this->url)
            : $message->line('Create an account first, then sign in to accept.')->action('Create your account', $this->url);
    }
}
