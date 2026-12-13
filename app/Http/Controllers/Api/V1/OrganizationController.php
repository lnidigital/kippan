<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\InviteToOrganization;
use App\Actions\Tallora\ManageOrganization;
use App\Actions\Tallora\SeedStarterLedger;
use App\Models\Organization;
use App\Models\OrganizationInvitation;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class OrganizationController extends ApiController
{
    /**
     * The organizations the user belongs to, and which one this request used.
     */
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $working = $user->organization()->id;

        return response()->json([
            'data' => $user->organizations()->orderBy('organization_user.id')->get()->map(fn (Organization $o) => [
                'id' => $o->id,
                'name' => $o->name,
                'role' => $o->getRelationValue('membership')?->getAttribute('role'),
                'current' => $o->id === $working,
            ])->values(),
        ]);
    }

    /**
     * A new organization, with the starter accounts and categories. The
     * app switches to it by sending its id from then on.
     */
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $user = $this->user($request);

        $organization = $user->createOrganization(trim($validated['name']), remember: false);
        (new SeedStarterLedger)->handle($user);

        return response()->json(['data' => [
            'id' => $organization->id,
            'name' => $organization->name,
            'role' => Organization::OWNER,
            'current' => true,
        ]], 201);
    }

    /**
     * One organization: its people and, for the owner, its open invitations.
     */
    public function show(Request $request, int $organization): JsonResponse
    {
        $user = $this->user($request);

        return response()->json(['data' => $this->details($this->member($user, $organization), $user)]);
    }

    public function update(Request $request, int $organization): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:255']]);
        $user = $this->user($request);
        $org = $this->member($user, $organization);

        (new ManageOrganization)->rename($user, $org, $validated['name']);

        return response()->json(['data' => $this->details($org->refresh(), $user)]);
    }

    public function destroy(Request $request, int $organization): Response
    {
        $user = $this->user($request);
        (new ManageOrganization)->delete($user, $this->member($user, $organization));

        return response()->noContent();
    }

    /** Invites someone by email. The link comes back too, for the phone's share sheet. */
    public function invite(Request $request, int $organization): JsonResponse
    {
        $validated = $request->validate(['email' => ['required', 'email', 'max:255']]);
        $user = $this->user($request);

        [$invitation, $sent] = (new InviteToOrganization)->handle($user, $this->member($user, $organization), $validated['email']);

        return response()->json(['data' => $this->invitation($invitation), 'emailed' => $sent], 201);
    }

    public function withdraw(Request $request, int $organization, int $invitation): Response
    {
        $user = $this->user($request);
        (new ManageOrganization)->withdrawInvitation($user, $this->member($user, $organization), $invitation);

        return response()->noContent();
    }

    /** The owner removes someone; anyone removing themselves leaves. */
    public function removeMember(Request $request, int $organization, int $member): Response
    {
        $user = $this->user($request);
        $org = $this->member($user, $organization);

        $member === $user->id
            ? (new ManageOrganization)->leave($user, $org)
            : (new ManageOrganization)->removeMember($user, $org, $member);

        return response()->noContent();
    }

    public function transfer(Request $request, int $organization): JsonResponse
    {
        $validated = $request->validate(['user_id' => ['required', 'integer']]);
        $user = $this->user($request);
        $org = $this->member($user, $organization);

        (new ManageOrganization)->transferOwnership($user, $org, (int) $validated['user_id']);

        return response()->json(['data' => $this->details($org, $user)]);
    }

    private function member(User $user, int $id): Organization
    {
        return $user->organizations()->findOrFail($id);
    }

    /**
     * @return array<string, mixed>
     */
    private function details(Organization $organization, User $viewer): array
    {
        $owner = $organization->isOwnedBy($viewer);

        return [
            'id' => $organization->id,
            'name' => $organization->name,
            'role' => $owner ? Organization::OWNER : Organization::MEMBER,
            'members' => $organization->users()->orderBy('organization_user.id')->get()->map(fn (User $m) => [
                'id' => $m->id,
                'name' => $m->name,
                'email' => $m->email,
                'avatar_url' => $m->apiAvatarUrl(),
                'role' => $m->getRelationValue('membership')?->getAttribute('role'),
                'me' => $m->id === $viewer->id,
            ])->values(),
            'invitations' => $owner
                ? $organization->invitations()->latest()->get()->map(fn (OrganizationInvitation $i) => $this->invitation($i))->values()
                : [],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function invitation(OrganizationInvitation $invitation): array
    {
        return [
            'id' => $invitation->id,
            'email' => $invitation->email,
            'url' => $invitation->url(),
        ];
    }
}
