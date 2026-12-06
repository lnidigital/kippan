<?php

namespace App\Actions\Tallora;

use App\Models\Envelope;
use App\Models\User;
use App\Tallora\LedgerRules;
use App\Tallora\Today;
use Illuminate\Validation\ValidationException;

/**
 * Creates or replaces the envelope with this app id. A category has at most
 * one envelope.
 */
class UpsertEnvelope
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?User $user): array
    {
        return [
            'categoryId' => ['required', 'string', LedgerRules::owned($user, 'categories')],
            'budgetCents' => ['required', 'integer', 'between:0,'.LedgerRules::MAX_CENTS],
            'rollover' => ['sometimes', 'boolean'],
            'targetCents' => ['sometimes', 'nullable', 'integer', 'between:1,'.LedgerRules::MAX_CENTS],
            'targetDate' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
            'startsOn' => ['sometimes', 'nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     */
    public function handle(User $user, string $clientId, array $input): Envelope
    {
        $categoryId = (int) $user->categories()->where('client_id', $input['categoryId'])->value('id');

        $taken = $user->envelopes()
            ->where('category_id', $categoryId)
            ->where('client_id', '!=', $clientId)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'categoryId' => ['This category already has an envelope.'],
            ]);
        }

        $envelope = $user->envelopes()->firstOrNew(['client_id' => $clientId]);

        $envelope->fill([
            'category_id' => $categoryId,
            'budget_cents' => $input['budgetCents'],
            'rollover' => (bool) ($input['rollover'] ?? false),
            'target_cents' => $input['targetCents'] ?? null,
            'target_date' => isset($input['targetCents']) ? ($input['targetDate'] ?? null) : null,
            // A goal counts from the period it was made in, unless told otherwise.
            'starts_on' => isset($input['targetCents'])
                ? ($input['startsOn'] ?? $envelope->starts_on?->toDateString() ?? Today::for($user)->format('Y-m-d'))
                : null,
        ])->save();

        return $envelope->load('category:id,client_id');
    }
}
