<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Carbon;

/**
 * A ledger and the people who share it: its accounts, categories, budgets,
 * rules and entries, and its period and currency.
 *
 * @property int $id
 * @property string $name
 * @property string $currency_symbol
 * @property int $period_start_day
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['name', 'currency_symbol', 'period_start_day'])]
class Organization extends Model
{
    protected static function booted(): void
    {
        // The database drops the attachment rows with the organization, but
        // not the files on the attachments disk.
        static::deleting(function (Organization $organization): void {
            TransactionAttachment::purge(TransactionAttachment::query()->where('organization_id', $organization->id));
        });
    }

    public const OWNER = 'owner';

    public const MEMBER = 'member';

    /**
     * Defaults matching the database, so one created in this request has them too.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'currency_symbol' => '$',
        'period_start_day' => 1,
    ];

    protected function casts(): array
    {
        return ['period_start_day' => 'integer'];
    }

    /**
     * @return BelongsToMany<User, $this, Pivot, 'membership'>
     */
    public function users(): BelongsToMany
    {
        return $this->belongsToMany(User::class)->withPivot('role')->withTimestamps()->as('membership');
    }

    /**
     * @return HasMany<OrganizationInvitation, $this>
     */
    public function invitations(): HasMany
    {
        return $this->hasMany(OrganizationInvitation::class);
    }

    public function roleOf(User $user): ?string
    {
        /** @var string|null */
        return $this->users()->whereKey($user->id)->first()?->getRelationValue('membership')?->getAttribute('role');
    }

    public function isOwnedBy(User $user): bool
    {
        return $this->roleOf($user) === self::OWNER;
    }

    /**
     * @return HasMany<Account, $this>
     */
    public function accounts(): HasMany
    {
        return $this->hasMany(Account::class);
    }

    /**
     * @return HasMany<Category, $this>
     */
    public function categories(): HasMany
    {
        return $this->hasMany(Category::class);
    }

    /**
     * @return HasMany<Envelope, $this>
     */
    public function envelopes(): HasMany
    {
        return $this->hasMany(Envelope::class);
    }

    /**
     * @return HasMany<BillRule, $this>
     */
    public function billRules(): HasMany
    {
        return $this->hasMany(BillRule::class);
    }

    /**
     * @return HasMany<Transaction, $this>
     */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    /**
     * @return HasMany<RecurringDismissal, $this>
     */
    public function recurringDismissals(): HasMany
    {
        return $this->hasMany(RecurringDismissal::class);
    }

    /**
     * @return HasMany<DeletedImport, $this>
     */
    public function deletedImports(): HasMany
    {
        return $this->hasMany(DeletedImport::class);
    }

    /**
     * @return HasMany<CardPerk, $this>
     */
    public function cardPerks(): HasMany
    {
        return $this->hasMany(CardPerk::class);
    }

    /**
     * @return HasMany<ImportBatch, $this>
     */
    public function importBatches(): HasMany
    {
        return $this->hasMany(ImportBatch::class);
    }

    /**
     * Categorizing and tagging rules, in the order they are checked.
     *
     * @return HasMany<EntryRule, $this>
     */
    public function entryRules(): HasMany
    {
        return $this->hasMany(EntryRule::class)->orderBy('position')->orderBy('id');
    }

    /**
     * @return HasMany<Tag, $this>
     */
    public function tags(): HasMany
    {
        return $this->hasMany(Tag::class);
    }

    /**
     * @return HasMany<ImportLayout, $this>
     */
    public function importLayouts(): HasMany
    {
        return $this->hasMany(ImportLayout::class);
    }
}
