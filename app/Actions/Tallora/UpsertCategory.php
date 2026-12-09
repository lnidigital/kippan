<?php

namespace App\Actions\Tallora;

use App\Models\Category;
use App\Models\User;

/**
 * Creates or replaces the category with this app id.
 */
class UpsertCategory
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:255'],
            'description' => ['sometimes', 'nullable', 'string', 'max:500'],
            'hueIndex' => ['required', 'integer', 'between:0,255'],
            'isIncome' => ['sometimes', 'boolean'],
            'hidden' => ['sometimes', 'boolean'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, string $clientId, array $input): Category
    {
        $category = $user->categories()->firstOrNew(['client_id' => $clientId]);

        $category->fill([
            'name' => $input['name'],
            // Left as it was by an app that does not send it.
            'description' => array_key_exists('description', $input) ? (trim((string) $input['description']) ?: null) : $category->description,
            'hue_index' => $input['hueIndex'],
            'is_income' => (bool) ($input['isIncome'] ?? false),
            // An older app that does not know the flag leaves it as it was.
            'hidden' => array_key_exists('hidden', $input) ? (bool) $input['hidden'] : (bool) $category->hidden,
        ])->save();

        return $category;
    }
}
