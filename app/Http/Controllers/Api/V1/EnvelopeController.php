<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\DeleteEnvelope;
use App\Actions\Tallora\UpsertEnvelope;
use App\Http\Requests\Api\V1\UpsertEnvelopeRequest;
use App\Http\Resources\EnvelopeResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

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
    public function update(UpsertEnvelopeRequest $request, string $envelope, UpsertEnvelope $upsert): JsonResponse
    {
        $model = $upsert->handle($this->user($request), $envelope, $request->validated());

        return (new EnvelopeResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    public function destroy(Request $request, string $envelope, DeleteEnvelope $delete): Response
    {
        $delete->handle($this->user($request), $envelope);

        return response()->noContent();
    }
}
