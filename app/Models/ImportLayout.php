<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * How one bank's CSV file is laid out, saved the first time a user imports
 * it so the next file from that bank imports without questions.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $signature
 * @property string $name
 * @property array<string, mixed> $layout
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['signature', 'name', 'layout'])]
class ImportLayout extends Model
{
    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'layout' => 'array',
        ];
    }

    /**
     * @return BelongsTo<Organization, $this>
     */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }
}
