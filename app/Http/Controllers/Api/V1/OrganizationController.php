<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\SeedStarterLedger;
use App\Models\Organization;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
