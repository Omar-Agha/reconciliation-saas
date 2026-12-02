<?php

declare(strict_types=1);

namespace App\Modules\Tenancy\Notifications;

use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class OrganizationInvitationNotice extends Notification
{
    public function __construct(private readonly string $organizationName, private readonly string $url) {}

    /** @return list<string> */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject(__('Invitation to :organization', ['organization' => $this->organizationName]))
            ->line(__('You have been invited to join :organization.', ['organization' => $this->organizationName]))
            ->line(__('Sign in with the email address that received this invitation to join the organization. The link expires after seven days.'))
            ->action(__('View invitation'), $this->url);
    }
}
