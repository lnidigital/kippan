<?php

namespace App\Listeners;

use App\Actions\Tallora\SeedStarterLedger;
use App\Models\User;
use Illuminate\Auth\Events\Registered;

/**
 * Gives every new account, whether made on the web or in the app, the
 * starter accounts and categories.
 */
class SeedNewUsersLedger
{
    public function handle(Registered $event): void
    {
        if ($event->user instanceof User) {
            (new SeedStarterLedger)->handle($event->user);
        }
    }
}
