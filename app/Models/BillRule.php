<?php

namespace App\Models;

use App\Enums\Cadence;
use App\Models\Concerns\RecordsCreator;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A repeating commitment, expanded into dates on demand. Never written into
 * the ledger as transactions.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $client_id
 * @property string $name
 * @property int $amount_cents
 * @property int $account_id
 * @property int|null $category_id
 * @property Cadence $cadence
 * @property int $anchor_day
 * @property int $anchor_month
 * @property Carbon $starts_on
 * @property Carbon|null $ends_on
 * @property bool $paused
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'client_id', 'name', 'amount_cents', 'account_id', 'category_id', 'cadence',
    'anchor_day', 'anchor_month', 'starts_on', 'ends_on', 'paused',
])]
class BillRule extends Model
{
    use RecordsCreator;

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'amount_cents' => 'integer',
            'cadence' => Cadence::class,
            'anchor_day' => 'integer',
            'anchor_month' => 'integer',
            'starts_on' => 'date',
            'ends_on' => 'date',
            'paused' => 'boolean',
        ];
    }

    /**
     * @return HasMany<BillRuleComment, $this>
     */
    public function comments(): HasMany
    {
        return $this->hasMany(BillRuleComment::class);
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
}
