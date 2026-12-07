<?php

namespace App\Actions\Tallora;

use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use App\Notifications\OrganizationInvitationNotification;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Invites an email address to an organization, and emails them the link.
 * Only the owner can invite.
 */
class InviteToOrganization
{
    /**
     * @return array{0: OrganizationInvitation, 1: bool} The invitation, and whether the email was sent.
     */
    public function handle(User $inviter, Organization $organization, string $email): array
    {
        abort_unless($organization->isOwnedBy($inviter), 403);

        $email = Str::lower(trim($email));

        if ($organization->users()->whereRaw('lower(email) = ?', [$email])->exists()) {
            throw ValidationException::withMessages(['email' => __('They are already a member.')]);
        }

        $invitation = $organization->invitations()->firstOrCreate(
            ['email' => $email],
            ['token' => Str::random(48), 'invited_by' => $inviter->id],
        );

        try {
            Notification::route('mail', $email)->notify(new OrganizationInvitationNotification($invitation));
            $sent = true;
        } catch (Throwable $e) {
            report($e);
            $sent = false;
        }

        return [$invitation, $sent];
    }
}
