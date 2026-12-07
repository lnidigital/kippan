<?php

namespace App\Notifications;

use App\Models\OrganizationInvitation;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class OrganizationInvitationNotification extends Notification
{
    public function __construct(public OrganizationInvitation $invitation) {}

    /**
     * @return list<string>
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $organization = $this->invitation->organization;
        $inviter = $this->invitation->inviter()->value('name') ?? __('Someone');

        return (new MailMessage)
            ->subject(__(':name invited you to :organization on Kippan', ['name' => $inviter, 'organization' => $organization->name]))
            ->line(__(':name invited you to share the :organization budget on Kippan.', ['name' => $inviter, 'organization' => $organization->name]))
            ->action(__('Join :organization', ['organization' => $organization->name]), $this->invitation->url())
            ->line(__('Sign in or create an account with this email address (:email) to accept.', ['email' => $this->invitation->email]));
    }
}
