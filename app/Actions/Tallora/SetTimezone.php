<?php

namespace App\Actions\Tallora;

use App\Models\User;

/**
 * Records the zone the user's browser reports, so the web can tell what day
 * it is for them. Without it, an evening in the Americas is already tomorrow
 * on the server's clock.
 */
class SetTimezone
{
    /**
     * @return array<string, array<int, string>>
     */
    public static function rules(): array
    {
        return [
            'timezone' => ['required', 'string', 'max:64', 'timezone:all'],
        ];
    }

    /**
     * @return bool Whether the stored zone changed.
     */
    public function handle(User $user, string $timezone): bool
    {
        if ($user->timezone === $timezone) {
            return false;
        }

        $user->forceFill(['timezone' => $timezone])->save();

        return true;
    }
}
