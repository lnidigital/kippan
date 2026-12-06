<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\TransactionKind;
use App\Http\Requests\Api\V1\UpsertTransferRequest;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A transfer is two mirrored transactions sharing a transfer id. They are only
 * written and deleted together, so the ledger can never hold half of one.
 */
class TransferController extends ApiController
{
    /**
     * Create or replace both halves of the transfer with this app id.
     */
    public function update(UpsertTransferRequest $request, string $transfer): JsonResponse
    {
        $user = $this->user($request);
        $halves = [
            $request->validated('fromTransactionId') => [$request->validated('fromAccountId'), -1],
            $request->validated('toTransactionId') => [$request->validated('toAccountId'), 1],
        ];

        $clash = $user->transactions()
            ->whereIn('client_id', array_keys($halves))
            ->where(fn ($query) => $query->whereNull('transfer_id')->orWhere('transfer_id', '!=', $transfer))
            ->exists();

        if ($clash) {
            throw ValidationException::withMessages([
                'fromTransactionId' => ['A transaction id is already used by another entry.'],
            ]);
        }

        $existed = $user->transactions()->where('transfer_id', $transfer)->exists();

        $rows = DB::transaction(function () use ($user, $request, $transfer, $halves) {
            $user->transactions()->where('transfer_id', $transfer)->delete();

            $rows = [];

            foreach ($halves as $clientId => [$accountClientId, $sign]) {
                $rows[] = $user->transactions()->create([
                    'client_id' => $clientId,
                    'date' => $request->validated('date'),
                    'account_id' => $this->accountId($user, $accountClientId),
                    'amount_cents' => $sign * (int) $request->validated('amountCents'),
                    'kind' => TransactionKind::Transfer,
                    'note' => $request->validated('note'),
                    'transfer_id' => $transfer,
                ])->load('account:id,client_id', 'category:id,client_id');
            }

            return $rows;
        });

        return TransactionResource::collection($rows)->response()->setStatusCode($existed ? 200 : 201);
    }

    /**
     * Delete both halves of a transfer.
     */
    public function destroy(Request $request, string $transfer): Response
    {
        $deleted = $this->user($request)->transactions()->where('transfer_id', $transfer)->delete();

        abort_if($deleted === 0, 404);

        return response()->noContent();
    }
}
