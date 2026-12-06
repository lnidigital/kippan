<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\UpsertTransactionRequest;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class TransactionController extends ApiController
{
    private const RELATIONS = ['account:id,client_id', 'category:id,client_id'];

    /**
     * List transactions, newest first, optionally filtered by date range,
     * account, category or kind.
     */
    public function index(Request $request): AnonymousResourceCollection
    {
        $filters = $request->validate([
            'from' => ['nullable', 'date_format:Y-m-d'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from'],
            'account' => ['nullable', 'string'],
            'category' => ['nullable', 'string'],
            'kind' => ['nullable', Rule::in(['expense', 'income', 'transfer'])],
            'per_page' => ['nullable', 'integer', 'between:1,500'],
        ]);

        $user = $this->user($request);

        $transactions = $user->transactions()
            ->with(self::RELATIONS)
            ->when($filters['from'] ?? null, fn ($query, $from) => $query->whereDate('date', '>=', $from))
            ->when($filters['to'] ?? null, fn ($query, $to) => $query->whereDate('date', '<=', $to))
            ->when($filters['account'] ?? null, fn ($query, $account) => $query->where('account_id', $this->accountId($user, $account)))
            ->when($filters['category'] ?? null, fn ($query, $category) => $query->where('category_id', $this->categoryId($user, $category)))
            ->when($filters['kind'] ?? null, fn ($query, $kind) => $query->where('kind', $kind))
            ->orderByDesc('date')
            ->orderByDesc('id')
            ->paginate((int) ($filters['per_page'] ?? 100))
            ->withQueryString();

        return TransactionResource::collection($transactions);
    }

    public function show(Request $request, string $transaction): TransactionResource
    {
        return new TransactionResource(
            $this->user($request)->transactions()->with(self::RELATIONS)->where('client_id', $transaction)->firstOrFail(),
        );
    }

    /**
     * Create or replace the expense or income with this app id.
     */
    public function update(UpsertTransactionRequest $request, string $transaction): JsonResponse
    {
        $user = $this->user($request);
        $model = $user->transactions()->firstOrNew(['client_id' => $transaction]);

        abort_if($model->transfer_id !== null, 409, 'This transaction is half of a transfer. Edit it through the transfers endpoint.');

        $model->fill([
            'date' => $request->validated('date'),
            'account_id' => $this->accountId($user, $request->validated('accountId')),
            'amount_cents' => $request->validated('amountCents'),
            'kind' => $request->validated('kind'),
            'category_id' => $this->categoryId($user, $request->validated('categoryId')),
            'note' => $request->validated('note'),
            'is_sample' => $request->boolean('isSample'),
        ])->save();

        $model->load(self::RELATIONS);

        return (new TransactionResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete a transaction. Deleting half of a transfer deletes both halves.
     */
    public function destroy(Request $request, string $transaction): Response
    {
        $this->user($request)->transactions()->where('client_id', $transaction)->firstOrFail()->delete();

        return response()->noContent();
    }
}
