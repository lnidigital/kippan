<?php

namespace App\Models;

use App\Enums\TransactionKind;
use App\Models\Concerns\RecordsCreator;
use App\Tallora\Format;
use DateTimeImmutable;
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
 * @property string|null $bank_description
 * @property string|null $bank_reference
 * @property Carbon|null $posted_on
 * @property string|null $check_number
 * @property string|null $bank_category
 * @property string|null $payment_type
 * @property string|null $foreign_amount
 * @property string|null $foreign_currency
 * @property int|null $balance_cents
 * @property string|null $location
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'client_id', 'date', 'account_id', 'amount_cents', 'kind', 'category_id',
    'note', 'transfer_id', 'is_sample',
    'bank_description', 'bank_reference', 'posted_on', 'check_number', 'bank_category',
    'payment_type', 'foreign_amount', 'foreign_currency', 'balance_cents', 'location',
])]
class Transaction extends Model
{
    use RecordsCreator;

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
            'posted_on' => 'date',
            'foreign_amount' => 'decimal:4',
            'balance_cents' => 'integer',
        ];
    }

    /** The fields the bank's CSV filled in, for showing; empty for entries added by hand. */
    public const BANK_FIELDS = ['bank_description', 'bank_reference', 'posted_on', 'check_number', 'bank_category',
        'payment_type', 'foreign_amount', 'foreign_currency', 'balance_cents', 'location'];

    public function hasBankDetails(): bool
    {
        foreach (self::BANK_FIELDS as $field) {
            if ($this->{$field} !== null && $this->{$field} !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * The bank's details as label => text, in a fixed order, for the details
     * view. Empty for entries added by hand.
     *
     * @return array<string, string>
     */
    public function bankDetails(string $symbol): array
    {
        $foreign = $this->foreign_amount === null ? null
            : rtrim(rtrim(number_format((float) $this->foreign_amount, 4, '.', ','), '0'), '.').($this->foreign_currency ? ' '.$this->foreign_currency : '');

        return array_filter([
            __('Bank description') => $this->bank_description,
            __('Type') => $this->payment_type,
            __('Bank category') => $this->bank_category,
            __('Location') => $this->location,
            __('Posted') => $this->posted_on ? Format::fullDate(DateTimeImmutable::createFromInterface($this->posted_on)) : null,
            __('Foreign amount') => $foreign,
            __('Balance after') => $this->balance_cents === null ? null : Format::money($this->balance_cents, $symbol),
            __('Check number') => $this->check_number,
            __('Reference') => $this->bank_reference,
        ], fn ($v) => $v !== null && $v !== '');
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
