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
        $invitation = OrganizationInvitation::with('organization')->where('token', $token)->first();

        if ($invitation === null) {
            return view('invitations.problem', ['message' => __('This invitation has been used or withdrawn. Ask for a new one.')]);
        }

        /** @var User|null $user */
        $user = $request->user();

        if ($user === null) {
            return $this->signInFirst($request, $invitation);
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

        // The link was emailed to this address, so whoever opened it can read that inbox.
        if (! $user->hasVerifiedEmail()) {
            $user->markEmailAsVerified();
        }

        return redirect()->route('today')->with('status', __('You joined :organization.', ['organization' => $organization->name]));
    }

    /**
     * Not signed in: to sign-up when the invited address has no account yet,
     * otherwise to log-in, with the address filled in. Either one comes
     * back here afterwards to accept.
     */
    private function signInFirst(Request $request, OrganizationInvitation $invitation): RedirectResponse
    {
        $request->session()->put('url.intended', $request->fullUrl());
        $request->session()->put('invitation', [
            'organization' => $invitation->organization->name,
            'email' => $invitation->email,
        ]);

        $exists = User::query()->whereRaw('lower(email) = ?', [Str::lower($invitation->email)])->exists();

        return redirect()->route($exists ? 'login' : 'register', ['email' => $invitation->email]);
    }
}
