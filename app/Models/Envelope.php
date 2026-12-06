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
 * @property int $user_id
 * @property string $client_id
 * @property int $category_id
 * @property int $budget_cents
 * @property bool $rollover
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['client_id', 'category_id', 'budget_cents', 'rollover'])]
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
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<Category, $this>
     */
    public function category(): BelongsTo
    {
        return $this->belongsTo(Category::class);
    }
}
