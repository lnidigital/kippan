<?php

namespace App\Actions\Tallora;

use App\Models\Transaction;
use App\Models\User;
use App\Tallora\Import\Layout;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Writes the rows of a bank file the user kept, and remembers the file's
 * layout for that bank's next one.
 *
 * Each row's id comes from the row itself (account, date, amount, merchant),
 * so importing an overlapping file later adds only what is new.
 */
class ImportTransactions
{
    /**
     * @param  list<array{key: string, date: string, description: string, cents: int, kind: string, categoryId: ?string, details?: array<string, mixed>}>  $rows
     * @return int How many entries were written.
     */
    public function handle(User $user, string $accountId, array $rows, string $signature, Layout $layout): int
    {
        $keep = array_values(array_filter($rows, fn ($row) => in_array($row['kind'], ['expense', 'income'], true)));
        $rules = UpsertTransaction::rules($user);
        /** @var array<string, bool> $income Category id => whether it is for income. */
        $income = $user->categories()->pluck('is_income', 'client_id')->map(fn ($v) => (bool) $v)->all();

        $inputs = [];
        $details = [];

        foreach ($keep as $row) {
            $input = [
                'date' => $row['date'],
                'accountId' => $accountId,
                // A row kept as spending is money out, whichever way the bank signed it.
                'amountCents' => $row['kind'] === 'expense' ? -abs($row['cents']) : abs($row['cents']),
                'kind' => $row['kind'],
                'categoryId' => $row['categoryId'] ?: null,
                'note' => $row['description'],
            ];

            // Income and spending never share a category: a salary filed under Groceries would count as spending.
            if ($input['categoryId'] !== null && ($income[$input['categoryId']] ?? null) !== ($row['kind'] === 'income')) {
                $input['categoryId'] = null;
            }

            $validator = Validator::make($input, $rules);

            if ($validator->fails()) {
                throw ValidationException::withMessages([
                    'rows' => __('The row dated :date could not be imported: :reason', ['date' => $row['date'], 'reason' => $validator->errors()->first()]),
                ]);
            }

            $inputs[$row['key']] = $validator->validated();
            $details[$row['key']] = array_intersect_key($row['details'] ?? [], array_flip(Transaction::BANK_FIELDS));
        }

        DB::transaction(function () use ($user, $inputs, $details, $signature, $layout) {
            $upsert = new UpsertTransaction;
            $rules = ApplyRules::for($user->organization());

            foreach ($inputs as $key => $input) {
                $transaction = $upsert->handle($user, $key, $input);

                if (($details[$key] ?? []) !== []) {
                    $transaction->fill($details[$key])->save();
                }

                // The category was settled in the review; rules add their tags.
                if (! $rules->isEmpty()) {
                    $rules->apply($transaction, categorize: false);
                }
            }

            // Brought back on purpose: no longer a deletion to remember.
            $user->deletedImports()->whereIn('key', array_keys($inputs))->delete();

            $user->importLayouts()->updateOrCreate(
                ['signature' => $signature],
                ['name' => $layout->name !== '' ? $layout->name : __('My bank'), 'layout' => $layout->toArray()],
            );
        });

        return count($inputs);
    }
}
