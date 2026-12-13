<?php

namespace App\Models\Concerns;

use App\Models\User;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Auth;

/**
 * Stamps created_by with whoever is signed in (website or app) when the row
 * is first saved; imports and sync count as the person doing them.
 *
 * @property int|null $created_by
 * @property-read User|null $creator
 */
trait RecordsCreator
{
    public static function bootRecordsCreator(): void
    {
        static::creating(function ($model): void {
            if ($model->created_by === null && Auth::id() !== null) {
                $model->created_by = (int) Auth::id();
            }
        });
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }
}
