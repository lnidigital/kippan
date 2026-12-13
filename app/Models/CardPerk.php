<?php

namespace App\Models;

use App\Models\Concerns\RecordsCreator;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One perk of a credit card: a reward rate on a category, a statement
 * credit that resets on a schedule, or the card's annual fee.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $account_client_id
 * @property string $kind reward | credit | fee
 * @property string $name
 * @property int|null $rate_bp reward rate in basis points: 300 is 3%
 * @property string|null $category_client_id reward category; null is everything else
 * @property int|null $amount_cents
 * @property string|null $cadence monthly | quarterly | semiannual | yearly
 * @property string|null $merchant text a matching entry's note contains
 * @property int|null $month month the fee is charged, 1-12
 * @property string|null $notes
 */
class CardPerk extends Model
{
    use RecordsCreator;

    public const KINDS = ['reward', 'credit', 'fee'];

    public const CADENCES = ['monthly', 'quarterly', 'semiannual', 'yearly'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return [
            'rate_bp' => 'integer',
            'amount_cents' => 'integer',
            'month' => 'integer',
            'today_hidden_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** Marked "Not interested": not on Today for anyone, still on Perks. */
    public function hiddenFromToday(): bool
    {
        return $this->today_hidden_at !== null;
    }

    /** Hides it from Today for the whole organization, or shows it again. */
    public function hideFromToday(User $by, bool $hidden = true): void
    {
        $this->forceFill([
            'today_hidden_at' => $hidden ? now() : null,
            'today_hidden_by' => $hidden ? $by->id : null,
        ])->save();
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function todayHiddenBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'today_hidden_by');
    }

    /**
     * @return HasMany<CardPerkComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(CardPerkComment::class);
    }
}
