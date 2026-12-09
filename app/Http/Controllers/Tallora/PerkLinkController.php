<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A perk link from an email: switch to its organization, then open it.
 */
class PerkLinkController extends Controller
{
    public function __invoke(Request $request, int $organization, int $perk): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->switchOrganization($user->organizations()->findOrFail($organization));

        return redirect()->route('perks', ['perk' => $perk]);
    }
}
