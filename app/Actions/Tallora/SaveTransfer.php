<?php

namespace App\Actions\Tallora;

use App\Enums\TransactionKind;
use App\Models\Transaction;
use App\Models\User;
use App\Tallora\LedgerRules;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Creates or replaces both halves of a transfer. A transfer is two mirrored
 * transactions sharing a transfer id, only ever written together, so the
 * ledger can never hold half of one.
 */
class SaveTransfer
{
    /**
     * @return array<string, array<int, mixed>>
     */
    public static function rules(?User $user): array
    {
        return [
            'date' => ['required', 'date_format:Y-m-d'],
            'fromAccountId' => ['required', 'string', LedgerRules::owned($user, 'accounts')],
            'toAccountId' => ['required', 'string', 'different:fromAccountId', LedgerRules::owned($user, 'accounts')],
            // The magnitude moved; the halves are written as -amount and +amount.
            'amountCents' => ['required', 'integer', 'between:1,'.LedgerRules::MAX_CENTS],
            'note' => ['nullable', 'string', 'max:2000'],
            // The app ids of the outgoing and incoming halves.
            'fromTransactionId' => ['required', 'string', 'max:64'],
            'toTransactionId' => ['required', 'string', 'max:64', 'different:fromTransactionId'],
        ];
    }

    /**
     * @param  array<string, mixed>  $input  Validated against {@see rules()}.
     * @return array{0: list<Transaction>, 1: bool} The two halves, and whether the transfer already existed.
     */
    public function handle(User $user, string $transferId, array $input): array
    {
        /** @var array<string, array{0: string, 1: int}> $halves */
        $halves = [
            $input['fromTransactionId'] => [$input['fromAccountId'], -1],
            $input['toTransactionId'] => [$input['toAccountId'], 1],
        ];

        $clash = $user->transactions()
            ->whereIn('client_id', array_keys($halves))
            ->where(fn ($query) => $query->whereNull('transfer_id')->orWhere('transfer_id', '!=', $transferId))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'fromTransactionId' => ['A transaction id is already used by another entry.'],
            ]);
        }

        $existed = $user->transactions()->where('transfer_id', $transferId)->exists();

        $rows = DB::transaction(function () use ($user, $input, $transferId, $halves) {
            $user->transactions()->where('transfer_id', $transferId)->delete();

            $rows = [];

            foreach ($halves as $clientId => [$accountClientId, $sign]) {
                $rows[] = $user->transactions()->create([
                    'client_id' => $clientId,
                    'date' => $input['date'],
                    'account_id' => Lookup::account($user, $accountClientId),
                    'amount_cents' => $sign * (int) $input['amountCents'],
                    'kind' => TransactionKind::Transfer,
                    'note' => $input['note'] ?? null,
                    'transfer_id' => $transferId,
                ])->load('account:id,client_id', 'category:id,client_id');
            }

            return $rows;
        });

        return [$rows, $existed];
    }
}
