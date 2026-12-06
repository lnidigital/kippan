<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Api\V1\UpsertCategoryRequest;
use App\Http\Resources\CategoryResource;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;

class CategoryController extends ApiController
{
    public function index(Request $request): AnonymousResourceCollection
    {
        return CategoryResource::collection($this->user($request)->categories()->orderBy('id')->get());
    }

    public function show(Request $request, string $category): CategoryResource
    {
        return new CategoryResource($this->user($request)->categories()->where('client_id', $category)->firstOrFail());
    }

    /**
     * Create or replace the category with this app id.
     */
    public function update(UpsertCategoryRequest $request, string $category): JsonResponse
    {
        $model = $this->user($request)->categories()->firstOrNew(['client_id' => $category]);

        $model->fill([
            'name' => $request->validated('name'),
            'hue_index' => $request->validated('hueIndex'),
            'is_income' => $request->boolean('isIncome'),
        ])->save();

        return (new CategoryResource($model))->response()->setStatusCode($model->wasRecentlyCreated ? 201 : 200);
    }

    /**
     * Delete a category. Its transactions and bills become uncategorized and its
     * envelope is deleted with it.
     */
    public function destroy(Request $request, string $category): Response
    {
        $this->user($request)->categories()->where('client_id', $category)->firstOrFail()->delete();

        return response()->noContent();
    }
}
