<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * The sidebar's organization switcher.
 */
class SwitchOrganizationController extends Controller
{
    public function __invoke(Request $request, int $organization): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->switchOrganization($user->organizations()->findOrFail($organization));

        return redirect()->route('today');
    }
}
