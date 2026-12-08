<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Support\Carbon;

/**
 * A free label on entries, shared across the organization.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $name
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['organization_id', 'name'])]
class Tag extends Model
{
    public const MAX_LENGTH = 40;

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsToMany<Transaction, $this> */
    public function transactions(): BelongsToMany
    {
        return $this->belongsToMany(Transaction::class);
    }

    /**
     * "  Tax   deductible " → "tax deductible": trimmed, spaces collapsed, a
     * leading # dropped, lower case so "Work" and "work" are one tag.
     */
    public static function normalize(string $name): string
    {
        $name = preg_replace('/\s+/u', ' ', trim(ltrim(trim($name), '#'))) ?? '';

        return mb_substr(mb_strtolower($name), 0, self::MAX_LENGTH);
    }
}
