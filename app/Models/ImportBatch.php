<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A bank file that was imported: its date range, counts, and the original
 * file so it can be downloaded again.
 *
 * @property int $id
 * @property int $organization_id
 * @property int|null $user_id
 * @property string $account_client_id
 * @property string $account_name
 * @property string $filename
 * @property string|null $bank
 * @property int $row_count
 * @property int $imported_count
 * @property Carbon|null $first_date
 * @property Carbon|null $last_date
 * @property int $size
 * @property string $contents
 * @property Carbon $created_at
 */
class ImportBatch extends Model
{
    protected $guarded = ['id'];

    /** Never sent anywhere by accident: it is the whole bank file. */
    protected $hidden = ['contents'];

    protected function casts(): array
    {
        return [
            'first_date' => 'date',
            'last_date' => 'date',
        ];
    }

    /** @return BelongsTo<Organization, $this> */
    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public static function pack(string $bytes): string
    {
        return base64_encode((string) gzencode($bytes, 9));
    }

    /** The file exactly as it was uploaded. */
    public function bytes(): string
    {
        return (string) gzdecode((string) base64_decode($this->contents, true));
    }
}
