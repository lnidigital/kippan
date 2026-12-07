<?php

namespace App\Http\Controllers\Api\V1;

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
}
