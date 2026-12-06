<?php

namespace App\Actions\Tallora;

use App\Http\Resources\AccountResource;
use App\Http\Resources\BillRuleResource;
use App\Http\Resources\CategoryResource;
use App\Http\Resources\EnvelopeResource;
use App\Http\Resources\TransactionResource;
use App\Models\User;

/**
 * Everything a user has stored, in the app's backup format: the five stores
 * together, each as `{v, items}`. The app, the API and the web all read this
 * file back with {@see RestoreBackup}.
 */
class ExportBackup
{
    /**
     * @return array{app: string, kind: string, exportedAt: string, stores: array<string, array{v: int, items: array<int, mixed>}>}
     */
    public function handle(User $user): array
    {
        $relations = ['account:id,client_id', 'category:id,client_id'];
        $store = fn ($resources) => [
            'v' => RestoreBackup::SCHEMA_VERSION,
            'items' => $resources->resolve(),
        ];

        return [
            'app' => 'Kippan',
            'kind' => 'backup',
            'exportedAt' => now()->toIso8601String(),
            'stores' => [
                'accounts' => $store(AccountResource::collection($user->accounts()->orderBy('id')->get())),
                'categories' => $store(CategoryResource::collection($user->categories()->orderBy('id')->get())),
                'envelopes' => $store(EnvelopeResource::collection($user->envelopes()->with('category:id,client_id')->orderBy('id')->get())),
                'bills' => $store(BillRuleResource::collection($user->billRules()->with($relations)->orderBy('id')->get())),
                'transactions' => $store(TransactionResource::collection($user->transactions()->with($relations)->orderBy('date')->orderBy('id')->get())),
            ],
        ];
    }
}
