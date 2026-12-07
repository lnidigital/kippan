<?php

namespace App\Models;

use App\Enums\TransactionKind;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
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
        static::deleted(function (Transaction $transaction): void {
            if ($transaction->transfer_id === null) {
                return;
            }

            static::query()
                ->where('organization_id', $transaction->organization_id)
                ->where('transfer_id', $transaction->transfer_id)
                ->delete();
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
        ];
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
}
