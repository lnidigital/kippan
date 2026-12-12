<?php

namespace App\Actions\Tallora;

use App\Enums\TransactionKind;
use App\Models\Category;
use App\Models\EntryRule;
use App\Models\Organization;
use App\Models\Transaction;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Validation\ValidationException;

/**
 * Runs an organization's rules over entries: the first matching rule with a
 * category files an uncategorized entry, and every matching rule adds its
 * tags. A category someone picked is never replaced, and transfers are left
 * alone.
 */
class ApplyRules
{
    /**
     * @param  Collection<int, EntryRule>  $rules
     */
    public function __construct(private readonly Collection $rules) {}

    public static function for(Organization $organization): self
    {
        return new self($organization->entryRules()->with('category')->get());
    }

    public function isEmpty(): bool
    {
        return $this->rules->isEmpty();
    }

    /**
     * The category the rules give: the first matching rule whose category
     * suits the direction (income categories only for money in).
     *
     * @param  list<string|null>  $texts
     */
    public function category(array $texts, ?int $accountId, int $cents): ?Category
    {
        foreach ($this->rules as $rule) {
            if ($rule->category !== null && $rule->category->is_income === ($cents > 0) && $rule->matches($texts, $accountId, $cents)) {
                return $rule->category;
            }
        }

        return null;
    }

    /**
     * Every tag the matching rules add, without repeats.
     *
     * @param  list<string|null>  $texts
     * @return list<string>
     */
    public function tags(array $texts, ?int $accountId, int $cents): array
    {
        $tags = [];

        foreach ($this->rules as $rule) {
            if ($rule->tags && $rule->matches($texts, $accountId, $cents)) {
                array_push($tags, ...$rule->tags);
            }
        }

        return array_values(array_unique($tags));
    }

    /**
     * @return array{categorized: bool, tagged: bool}
     */
    public function apply(Transaction $entry, bool $categorize = true): array
    {
        $result = ['categorized' => false, 'tagged' => false];

        if ($entry->kind === TransactionKind::Transfer) {
            return $result;
        }

        $texts = [$entry->note, $entry->bank_description];

        if ($categorize && $entry->category_id === null && ($category = $this->category($texts, $entry->account_id, $entry->amount_cents)) !== null) {
            $entry->forceFill(['category_id' => $category->id])->save();
            $result['categorized'] = true;
        }

        $tagger = new TagEntry;
        $before = $entry->tags()->count();

        foreach ($this->tags($texts, $entry->account_id, $entry->amount_cents) as $tag) {
            try {
                $tagger->add($entry, $tag);
            } catch (ValidationException) {
                break; // Full: an entry keeps at most TagEntry::MAX_PER_ENTRY tags.
            }
        }

        $result['tagged'] = $entry->tags()->count() > $before;

        return $result;
    }

    /**
     * Runs over every entry in the organization.
     *
     * @return array{categorized: int, tagged: int}
     */
    public function applyToExisting(Organization $organization): array
    {
        $counts = ['categorized' => 0, 'tagged' => 0];

        if ($this->isEmpty()) {
            return $counts;
        }

        Transaction::query()
            ->where('organization_id', $organization->id)
            ->where('kind', '!=', TransactionKind::Transfer->value)
            ->chunkById(500, function ($entries) use (&$counts) {
                foreach ($entries as $entry) {
                    $result = $this->apply($entry);
                    $counts['categorized'] += (int) $result['categorized'];
                    $counts['tagged'] += (int) $result['tagged'];
                }
            });

        return $counts;
    }

    /** How many entries a rule matches now, for the rule form. */
    public static function countMatches(EntryRule $rule, Organization $organization): int
    {
        $count = 0;

        Transaction::query()
            ->where('organization_id', $organization->id)
            ->where('kind', '!=', TransactionKind::Transfer->value)
            ->select(['id', 'note', 'bank_description', 'account_id', 'amount_cents'])
            ->chunkById(1000, function ($entries) use ($rule, &$count) {
                foreach ($entries as $entry) {
                    $count += (int) $rule->matches([$entry->note, $entry->bank_description], $entry->account_id, $entry->amount_cents);
                }
            });

        return $count;
    }
}
