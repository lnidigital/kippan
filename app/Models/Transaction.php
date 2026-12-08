<?php

namespace App\Models;

use App\Enums\TransactionKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * One ledger row. amount_cents is signed in the direction money moved for the
 * account; the two halves of a transfer share a transfer_id.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $client_id
 * @property Carbon $date
 * @property int $account_id
 * @property int $amount_cents
 * @property TransactionKind $kind
 * @property int|null $category_id
 * @property string|null $note
 * @property string|null $transfer_id
 * @property bool $is_sample
 * @property int|null $needs_look_by
 * @property Carbon|null $needs_look_at
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'client_id', 'date', 'account_id', 'amount_cents', 'kind', 'category_id',
    'note', 'transfer_id', 'is_sample',
])]
class Transaction extends Model
{
    protected static function booted(): void
    {
        // Deleting one half of a transfer alone would leave the ledger out by
        // the transfer amount, so its partner goes with it.
        // Attached files go with the entry: the database drops the rows by
        // itself, but not the files they point at.
        static::deleting(function (Transaction $transaction): void {
            TransactionAttachment::purge(TransactionAttachment::query()->where('transaction_id', $transaction->id));
        });

        static::deleted(function (Transaction $transaction): void {
            if ($transaction->transfer_id === null) {
                return;
            }

            $partner = static::query()
                ->where('organization_id', $transaction->organization_id)
                ->where('transfer_id', $transaction->transfer_id);

            TransactionAttachment::purge(TransactionAttachment::query()->whereIn('transaction_id', (clone $partner)->select('id')));
            $partner->delete();
        });
    }

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'date' => 'date',
            'amount_cents' => 'integer',
            'kind' => TransactionKind::class,
            'is_sample' => 'boolean',
            'needs_look_at' => 'datetime',
        ];
    }

    /**
     * Who asked for a look at this entry, while it is waiting for an answer.
     *
     * @return BelongsTo<User, $this>
     */
    public function needsLookBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'needs_look_by');
    }

    /** Marks the entry as needing a look, or clears it with null. */
    public function flagForLook(?User $by): void
    {
        $this->forceFill([
            'needs_look_by' => $by?->id,
            'needs_look_at' => $by === null ? null : now(),
        ])->save();
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /**
     * @return BelongsTo<Account, $this>
     */
    public function account(): BelongsTo
    {
        return $this->belongsTo(Account::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }

    /**
     * @return HasMany<TransactionComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(TransactionComment::class);
    }

    /**
     * @return BelongsToMany<Tag, $this>
     */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    /**
     * @return HasMany<TransactionAttachment, $this>
     */
    public function attachments(): HasMany
    {
        return $this->hasMany(TransactionAttachment::class);
    }
}
