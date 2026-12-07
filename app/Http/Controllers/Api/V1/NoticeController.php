<?php

namespace App\Http\Controllers\Api\V1;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Hints a user closed for good, such as Today's "No budget set yet". Shared
 * with the web, so closing one in either place closes it in both.
 */
class NoticeController extends ApiController
{
    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate(['notice' => ['required', 'string', 'max:64', 'regex:/^[a-z0-9.\-]+$/']]);
        $user = $this->user($request);
        $user->dismiss($validated['notice']);

        return response()->json(['dismissed_notices' => $user->dismissed_notices ?? []]);
    }
}
