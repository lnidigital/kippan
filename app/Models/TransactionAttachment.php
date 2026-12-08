<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;

/**
 * A photo or document attached to an entry. The file is on [disk] at [path];
 * deleting the row through [purge] or [discard] removes the file too.
 *
 * @property int $id
 * @property int $organization_id
 * @property int $transaction_id
 * @property int|null $user_id
 * @property string $disk
 * @property string $path
 * @property string $name
 * @property string $mime
 * @property int $size
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['organization_id', 'user_id', 'disk', 'path', 'name', 'mime', 'size'])]
class TransactionAttachment extends Model
{
    /** @return BelongsTo<Transaction, $this> */
    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /** Removes the file and the row. */
    public function discard(): void
    {
        Storage::disk($this->disk)->delete($this->path);
        $this->delete();
    }

    /**
     * Deletes the files and rows of every attachment the query finds. For
     * deletes that go round the model (a restore wiping a ledger, say), where
     * the database alone would leave the files behind.
     *
     * @param  Builder<TransactionAttachment>  $query
     */
    public static function purge(Builder $query): void
    {
        $query->get(['id', 'disk', 'path'])->each(fn (TransactionAttachment $a) => $a->discard());
    }
}
