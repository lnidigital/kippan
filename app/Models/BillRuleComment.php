<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A comment on a recurring payment.
 *
 * @property int $id
 * @property int $user_id
 * @property int $bill_rule_id
 * @property string $body
 * @property Carbon|null $created_at
 */
#[Fillable(['user_id', 'body'])]
class BillRuleComment extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<BillRule, $this>
     */
    public function billRule(): BelongsTo
    {
        return $this->belongsTo(BillRule::class);
    }
}
