<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * Categorizes and tags entries whose description matches: starts with,
 * contains, ends with or is some text, never minding case. It can be limited
 * to one account and to spending or income. Rules are checked in order; the
 * first one with a category wins, and every matching rule adds its tags.
 *
 * @property int $id
 * @property int $organization_id
 * @property string $match
 * @property string $pattern
 * @property int|null $account_id
 * @property string $direction
 * @property int|null $category_id
 * @property list<string>|null $tags
 * @property int $position
 * @property int|null $created_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable(['organization_id', 'match', 'pattern', 'account_id', 'direction', 'category_id', 'tags', 'position', 'created_by'])]
class EntryRule extends Model
{
    public const MATCHES = ['starts_with' => 'starts with', 'contains' => 'contains', 'ends_with' => 'ends with', 'is' => 'is exactly'];

    public const DIRECTIONS = ['any' => 'Spending or income', 'out' => 'Spending', 'in' => 'Income'];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return ['tags' => 'array', 'position' => 'integer'];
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

    /**
     * Whether an entry fits: one of its descriptions (the note, or what the
     * bank called it) matches, on the rule's account, in the rule's direction.
     *
     * @param  list<string|null>  $texts
     */
    public function matches(array $texts, ?int $accountId, int $cents): bool
    {
        if ($this->account_id !== null && $this->account_id !== $accountId) {
            return false;
        }

        if (($this->direction === 'out' && $cents >= 0) || ($this->direction === 'in' && $cents <= 0)) {
            return false;
        }

        $pattern = self::fold($this->pattern);

        if ($pattern === '') {
            return false;
        }

        foreach ($texts as $text) {
            $text = self::fold((string) $text);

            if ($text !== '' && match ($this->match) {
                'starts_with' => str_starts_with($text, $pattern),
                'ends_with' => str_ends_with($text, $pattern),
                'is' => $text === $pattern,
                default => str_contains($text, $pattern),
            }) {
                return true;
            }
        }

        return false;
    }

    /** Lowercase with runs of spaces made one, so "SQ  *Cafe" matches "sq *". */
    public static function fold(string $text): string
    {
        return mb_strtolower(trim(preg_replace('/\s+/u', ' ', $text) ?? ''));
    }
}
