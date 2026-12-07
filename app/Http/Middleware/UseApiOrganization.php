<?php

namespace App\Http\Middleware;

use App\Models\User;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Picks the organization an API request works on: the one named in the
 * X-Kippan-Organization header if the user belongs to it, else their first.
 *
 * Never the one last chosen on the web, so switching there doesn't move the
 * phone app to another ledger behind its back.
 */
class UseApiOrganization
{
    public const HEADER = 'X-Kippan-Organization';

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            $asked = $request->header(self::HEADER);
            $organization = is_numeric($asked) ? $user->organizations()->whereKey((int) $asked)->first() : null;

            if ($asked !== null && $organization === null) {
                abort(403, 'You are not a member of that organization.');
            }

            $user->useOrganization($organization ?? $user->firstOrganization());
        }

        return $next($request);
    }
}
