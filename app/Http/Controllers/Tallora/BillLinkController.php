<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A link to a recurring payment, from an email or notification: switches to
 * its organization and opens it on Today.
 */
class BillLinkController extends Controller
{
    public function __invoke(Request $request, int $organization, string $bill): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->switchOrganization($user->organizations()->findOrFail($organization));

        return redirect()->route('today', ['bill' => $bill]);
    }
}
