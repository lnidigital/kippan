<?php

namespace App\Actions\Tallora;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * What can be done to an organization once it exists, from the web or the
 * app. The owner renames it, removes people, hands it to someone else and
 * deletes it; anyone else can leave. There is always exactly one owner.
 */
class ManageOrganization
{
    public function rename(User $actor, Organization $organization, string $name): void
    {
        $this->mustOwn($actor, $organization);
        $name = trim($name);

        if ($name === '' || mb_strlen($name) > 255) {
            throw ValidationException::withMessages(['name' => __('Give it a name of up to 255 characters.')]);
        }

        $organization->update(['name' => $name]);
    }

    public function removeMember(User $actor, Organization $organization, int $userId): void
    {
        $this->mustOwn($actor, $organization);

        if ($userId === $actor->id) {
            throw ValidationException::withMessages(['member' => __('You own this organization. Make someone else the owner before leaving.')]);
        }

        $organization->users()->detach($userId);
        User::whereKey($userId)->where('current_organization_id', $organization->id)->update(['current_organization_id' => null]);
    }

    public function leave(User $actor, Organization $organization): void
    {
        if (! $actor->belongsToOrganization($organization)) {
            abort(404);
        }

        if ($organization->isOwnedBy($actor)) {
            throw ValidationException::withMessages(['member' => __('You own this organization. Make someone else the owner before leaving.')]);
        }

        $organization->users()->detach($actor->id);

        if ($actor->current_organization_id === $organization->id) {
            $actor->forceFill(['current_organization_id' => null])->save();
        }
    }

    /** Hands the organization to another member; the old owner stays on as a member. */
    public function transferOwnership(User $actor, Organization $organization, int $userId): User
    {
        $this->mustOwn($actor, $organization);

        $next = $organization->users()->whereKey($userId)->first();

        if ($next === null || $next->id === $actor->id) {
            throw ValidationException::withMessages(['member' => __('Pick someone already in this organization.')]);
        }

        DB::transaction(function () use ($organization, $actor, $next) {
            $organization->users()->updateExistingPivot($next->id, ['role' => Organization::OWNER]);
            $organization->users()->updateExistingPivot($actor->id, ['role' => Organization::MEMBER]);
        });

        return $next;
    }

    public function delete(User $actor, Organization $organization): void
    {
        $this->mustOwn($actor, $organization);

        if ($actor->organizations()->count() < 2) {
            throw ValidationException::withMessages(['organization' => __('This is your only organization. Create another before deleting it.')]);
        }

        $organization->delete();
    }

    public function withdrawInvitation(User $actor, Organization $organization, int $invitationId): void
    {
        $this->mustOwn($actor, $organization);
        $organization->invitations()->whereKey($invitationId)->delete();
    }

    private function mustOwn(User $actor, Organization $organization): void
    {
        if (! $actor->belongsToOrganization($organization)) {
            abort(404);
        }

        abort_unless($organization->isOwnedBy($actor), 403);
    }
}
