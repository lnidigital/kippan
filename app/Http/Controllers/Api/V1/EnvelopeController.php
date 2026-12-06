<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\UpsertEnvelopeRequest;
use App\Http\Resources\EnvelopeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

class EnvelopeController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return EnvelopeResource::collection(
            $this->user($request)->envelopes()->with('category:id,client_id')->orderBy('id')->get(),
        );
    }

    public function show(Request $request, string $envelope): EnvelopeResource
    {
        return new EnvelopeResource(
            $this->user($request)->envelopes()->with('category:id,client_id')->where('client_id', $envelope)->firstOrFail(),
        );
    }

    /**
     * Create or replace the envelope with this app id.
     */
    public function update(UpsertEnvelopeRequest $request, string $envelope): JsonResponse
    {
        $user = $this->user($request);
        $categoryId = $this->categoryId($user, $request->validated('categoryId'));

        $taken = $user->envelopes()
            ->where('category_id', $categoryId)
            ->where('client_id', '!=', $envelope)
            ->exists();

        if ($taken) {
            throw ValidationException::withMessages([
                'categoryId' => ['This category already has an envelope.'],
            ]);
        }

        $model = $user->envelopes()->firstOrNew(['client_id' => $envelope]);

        $model->fill([
            'category_id' => $categoryId,
            'budget_cents' => $request->validated('budgetCents'),
            'rollover' => $request->boolean('rollover'),
        ])->save();

        $model->load('category:id,client_id');

        return (new EnvelopeResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $envelope): Response
    {
        $this->user($request)->envelopes()->where('client_id', $envelope)->firstOrFail()->delete();

        return response()->noContent();
    }
}
