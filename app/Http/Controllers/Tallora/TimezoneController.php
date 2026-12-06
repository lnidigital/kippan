<?php

namespace App\Http\Controllers\Tallora;

use App\Actions\Tallora\SetTimezone;
use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Receives the zone the browser reports on each full page load.
 */
class TimezoneController extends Controller
{
    public function __invoke(Request $request, SetTimezone $set): JsonResponse
    {
        $validated = $request->validate(SetTimezone::rules());

        /** @var User $user */
        $user = $request->user();

        return response()->json(['changed' => $set->handle($user, $validated['timezone'])]);
    }
}
