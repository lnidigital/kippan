<?php

namespace App\Actions\Tallora;

use App\Models\Tag;
use App\Models\Transaction;
use Illuminate\Validation\ValidationException;

/** Puts a tag on an entry, or takes one off. */
class TagEntry
{
    public const MAX_PER_ENTRY = 10;

    public function add(Transaction $entry, string $name): Tag
    {
        $name = Tag::normalize($name);

        if ($name === '') {
            throw ValidationException::withMessages(['tag' => __('Type a tag first.')]);
        }

        $tag = Tag::query()->firstOrCreate(['organization_id' => $entry->organization_id, 'name' => $name]);

        if (! $entry->tags()->whereKey($tag->id)->exists()) {
            if ($entry->tags()->count() >= self::MAX_PER_ENTRY) {
                throw ValidationException::withMessages(['tag' => __('An entry can have up to :max tags.', ['max' => self::MAX_PER_ENTRY])]);
            }
            $entry->tags()->attach($tag->id);
        }

        return $tag;
    }

    /** A tag no entry uses any more is deleted, so suggestions stay current. */
    public function remove(Transaction $entry, int $tagId): void
    {
        $entry->tags()->detach($tagId);

        Tag::query()
            ->whereKey($tagId)
            ->where('organization_id', $entry->organization_id)
            ->whereDoesntHave('transactions')
            ->delete();
    }
}
