<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\DeleteAccount;
use App\Actions\Tallora\UpsertAccount;
use App\Http\Requests\Api\V1\UpsertAccountRequest;
use App\Http\Resources\AccountResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class AccountController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return AccountResource::collection($this->user($request)->accounts()->orderBy('id')->get());
    }

    public function show(Request $request, string $account): AccountResource
    {
        return new AccountResource($this->user($request)->accounts()->where('client_id', $account)->firstOrFail());
    }

    /**
     * Create or replace the account with this app id.
     */
    public function update(UpsertAccountRequest $request, string $account, UpsertAccount $upsert): JsonResponse
    {
        $model = $upsert->handle($this->user($request), $account, $request->validated());

        return (new AccountResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete an account. One with transactions or bills must be archived instead.
     */
    public function destroy(Request $request, string $account, DeleteAccount $delete): Response
    {
        $delete->handle($this->user($request), $account);

        return response()->noContent();
    }
}
