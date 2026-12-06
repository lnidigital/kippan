<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\DeleteTransfer;
use App\Actions\Tallora\SaveTransfer;
use App\Http\Requests\Api\V1\UpsertTransferRequest;
use App\Http\Resources\TransactionResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A transfer is two mirrored transactions sharing a transfer id. They are only
 * written and deleted together, so the ledger can never hold half of one.
 */
class TransferController extends ApiController
{
    /**
     * Create or replace both halves of the transfer with this app id.
     */
    public function update(UpsertTransferRequest $request, string $transfer, SaveTransfer $save): JsonResponse
    {
        [$rows, $existed] = $save->handle($this->user($request), $transfer, $request->validated());

        return TransactionResource::collection($rows)->response()->setStatusCode($existed ? 200 : 201);
    }

    /**
     * Delete both halves of a transfer.
     */
    public function destroy(Request $request, string $transfer, DeleteTransfer $delete): Response
    {
        $delete->handle($this->user($request), $transfer);

        return response()->noContent();
    }
}
