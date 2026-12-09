<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A comment on a card perk, e.g. "@Jane I used the Uber credit, don't book one".
 */
#[Fillable(['user_id', 'body'])]
class CardPerkComment extends Model
{
    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<CardPerk, $this>
     */
    public function cardPerk(): BelongsTo
    {
        return $this->belongsTo(CardPerk::class);
    }
}
