<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\DeleteBillRule;
use App\Actions\Tallora\UpsertBillRule;
use App\Http\Requests\Api\V1\UpsertBillRuleRequest;
use App\Http\Resources\BillRuleResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class BillRuleController extends ApiController
{
    private const RELATIONS = ['account:id,client_id', 'category:id,client_id'];

    public function index(Request $request): AnonymousResourceCollection
    {
        return BillRuleResource::collection(
            $this->user($request)->billRules()->with(self::RELATIONS)->orderBy('id')->get(),
        );
    }

    public function show(Request $request, string $billRule): BillRuleResource
    {
        return new BillRuleResource(
            $this->user($request)->billRules()->with(self::RELATIONS)->where('client_id', $billRule)->firstOrFail(),
        );
    }

    /**
     * Create or replace the bill rule with this app id.
     */
    public function update(UpsertBillRuleRequest $request, string $billRule, UpsertBillRule $upsert): JsonResponse
    {
        $model = $upsert->handle($this->user($request), $billRule, $request->validated());

        return (new BillRuleResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $billRule, DeleteBillRule $delete): Response
    {
        $delete->handle($this->user($request), $billRule);

        return response()->noContent();
    }
}
