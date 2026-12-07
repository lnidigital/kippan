<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

/**
 * Accepting an invitation from its link. Guests are sent to sign in or
 * register first and come back here.
 */
class InvitationController extends Controller
{
    public function __invoke(Request $request, string $token): RedirectResponse|View
    {
        /** @var User $user */
        $user = $request->user();
        $invitation = OrganizationInvitation::with('organization')->where('token', $token)->first();

        if ($invitation === null) {
            return view('invitations.problem', ['message' => __('This invitation has been used or withdrawn. Ask for a new one.')]);
        }

        if (Str::lower($user->email) !== Str::lower($invitation->email)) {
            return view('invitations.problem', ['message' => __('This invitation was sent to :email, but you are signed in as :you. Sign in with that address to accept it.', [
                'email' => $invitation->email,
                'you' => $user->email,
            ])]);
        }

        $organization = $invitation->organization;

        if (! $user->belongsToOrganization($organization)) {
            $organization->users()->attach($user->id, ['role' => Organization::MEMBER]);
        }

        $invitation->delete();
        $user->switchOrganization($organization);

        return redirect()->route('today')->with('status', __('You joined :organization.', ['organization' => $organization->name]));
    }
}
