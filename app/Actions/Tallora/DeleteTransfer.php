<?php

namespace App\Actions\Tallora;

use App\Models\User;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Deletes both halves of a transfer.
 */
class DeleteTransfer
{
    public function handle(User $user, string $transferId): void
    {
        $deleted = $user->transactions()->where('transfer_id', $transferId)->delete();

        if ($deleted === 0) {
            throw new NotFoundHttpException;
        }
    }
}
