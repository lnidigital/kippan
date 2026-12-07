<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * An imported entry the user deleted, remembered by its import key.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $key
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['key'])]
class DeletedImport extends Model
{
    /** The prefix every imported entry's id starts with. */
    public const PREFIX = 'txn-imp-';

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * Remembers the imported ones among $clientIds.
     *
     * @param  iterable<string>  $clientIds
     */
    public static function remember(User $user, iterable $clientIds): void
    {
        foreach ($clientIds as $id) {
            if (str_starts_with($id, self::PREFIX)) {
                $user->deletedImports()->firstOrCreate(['key' => $id]);
            }
        }
    }
}
