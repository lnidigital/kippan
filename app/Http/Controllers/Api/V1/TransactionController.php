<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\DeleteTransaction;
use App\Actions\Tallora\UpsertTransaction;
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
    public function update(UpsertTransactionRequest $request, string $transaction, UpsertTransaction $upsert): JsonResponse
    {
        $model = $upsert->handle($this->user($request), $transaction, $request->validated());

        return (new TransactionResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete a transaction. Deleting half of a transfer deletes both halves.
     */
    public function destroy(Request $request, string $transaction, DeleteTransaction $delete): Response
    {
        $delete->handle($this->user($request), $transaction);

        return response()->noContent();
    }
}
