<?php

namespace App\Tallora;

use App\Models\User;
use DateTimeImmutable;
use DateTimeZone;

/**
 * What day it is for a user on the web: the date on their own calendar, in
 * the zone their browser reported. Until a browser has reported one, the
 * app's timezone is used.
 */
class Today
{
    public static function for(User $user): DateTimeImmutable
    {
        $zone = $user->timezone ?: config('app.timezone');

        return Day::only(now()->setTimezone(new DateTimeZone($zone)));
    }

    public static function ledger(User $user, bool $withHidden = false): Ledger
    {
        return Ledger::forUser($user, self::for($user), $withHidden);
    }
}
