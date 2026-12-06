<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\RestoreBackup;
use App\Http\Requests\Api\V1\RestoreBackupRequest;
use App\Http\Resources\AccountResource;
use App\Http\Resources\BillRuleResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\EnvelopeResource;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Everything a user has stored, in the same file format the app's
 * BackupService writes and reads.
 */
class BackupController extends ApiController
{
    public function show(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $relations = ['account:id,client_id', 'category:id,client_id'];
        $store = fn ($resources) => [
            'v' => RestoreBackupRequest::SCHEMA_VERSION,
            'items' => $resources->resolve($request),
        ];

        return response()->json([
            'app' => 'Tallora',
            'kind' => 'backup',
            'exportedAt' => now()->toIso8601String(),
            'stores' => [
                'accounts' => $store(AccountResource::collection($user->accounts()->orderBy('id')->get())),
                'categories' => $store(CategoryResource::collection($user->categories()->orderBy('id')->get())),
                'envelopes' => $store(EnvelopeResource::collection($user->envelopes()->with('category:id,client_id')->orderBy('id')->get())),
                'bills' => $store(BillRuleResource::collection($user->billRules()->with($relations)->orderBy('id')->get())),
                'transactions' => $store(TransactionResource::collection($user->transactions()->with($relations)->orderBy('date')->orderBy('id')->get())),
            ],
        ]);
    }

    /**
     * Replace everything the user has stored with an uploaded backup.
     */
    public function update(RestoreBackupRequest $request, RestoreBackup $restore): JsonResponse
    {
        /** @var array<string, array{v: int, items: array<int, array<string, mixed>>}> $stores */
        $stores = $request->validated('stores');

        return response()->json([
            'restored' => $restore->handle($this->user($request), $stores),
        ]);
    }
}
