<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A category's allowance per budget period. Spending against it is computed
 * from transactions, never stored here.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $client_id
 * @property int $category_id
 * @property int $budget_cents
 * @property bool $rollover
 * @property int|null $target_cents
 * @property Carbon|null $target_date
 * @property Carbon|null $starts_on
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['client_id', 'category_id', 'budget_cents', 'rollover', 'target_cents', 'target_date', 'starts_on'])]
class Envelope extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'budget_cents' => 'integer',
            'rollover' => 'boolean',
            'target_cents' => 'integer',
            'target_date' => 'date',
            'starts_on' => 'date',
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
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
