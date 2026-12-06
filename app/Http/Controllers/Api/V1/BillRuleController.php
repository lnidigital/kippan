<?php

namespace App\Http\Controllers\Api\V1;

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
    public function update(UpsertBillRuleRequest $request, string $billRule): JsonResponse
    {
        $user = $this->user($request);
        $model = $user->billRules()->firstOrNew(['client_id' => $billRule]);

        $model->fill([
            'name' => $request->validated('name'),
            'amount_cents' => $request->validated('amountCents'),
            'account_id' => $this->accountId($user, $request->validated('accountId')),
            'category_id' => $this->categoryId($user, $request->validated('categoryId')),
            'cadence' => $request->validated('cadence'),
            'anchor_day' => $request->validated('anchorDay'),
            'anchor_month' => $request->validated('anchorMonth', 1),
            'starts_on' => $request->validated('startsOn'),
            'ends_on' => $request->validated('endsOn'),
            'paused' => $request->boolean('paused'),
        ])->save();

        $model->load(self::RELATIONS);

        return (new BillRuleResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $billRule): Response
    {
        $this->user($request)->billRules()->where('client_id', $billRule)->firstOrFail()->delete();

        return response()->noContent();
    }
}
