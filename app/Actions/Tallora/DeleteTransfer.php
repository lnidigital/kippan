<?php

namespace App\Actions\Tallora;

use App\Models\DeletedImport;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Deletes both halves of a transfer.
 */
class DeleteTransfer
{
    public function handle(User $user, string $transferId): void
    {
        $ids = $user->transactions()->where('transfer_id', $transferId)->pluck('client_id')->all();

        if ($ids === []) {
            throw new NotFoundHttpException;
        }

        DB::transaction(function () use ($user, $transferId, $ids) {
            DeletedImport::remember($user, $ids);
            $user->transactions()->where('transfer_id', $transferId)->delete();
        });
    }
}
