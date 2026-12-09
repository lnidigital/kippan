<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A phone signed in to the app, that push notifications go to.
 *
 * @property int $id
 * @property int $user_id
 * @property string $device_token
 * @property string $platform
 */
#[Fillable(['user_id', 'device_token', 'platform'])]
class DeviceToken extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
