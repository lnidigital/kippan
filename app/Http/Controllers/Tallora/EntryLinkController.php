<?php

namespace App\Http\Controllers\Tallora;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * A link to one entry, as sent in a mention email: switches to the entry's
 * organization and opens it on Today.
 */
class EntryLinkController extends Controller
{
    public function __invoke(Request $request, int $organization, string $entry): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        $user->switchOrganization($user->organizations()->findOrFail($organization));

        return redirect()->route('today', ['entry' => $entry]);
    }
}
