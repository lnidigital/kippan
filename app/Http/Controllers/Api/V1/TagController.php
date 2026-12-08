<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\TagEntry;
use App\Models\Tag;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** Tags on entries, and which entries carry tags or files, for the app. */
class TagController extends ApiController
{
    /**
     * Everything Activity marks on a row beyond the ledger itself: each
     * entry's tags, which entries have files, and every tag for suggestions.
     */
    public function extras(Request $request): JsonResponse
    {
        $organization = $this->user($request)->organization();

        $tags = [];
        DB::table('tag_transaction')
            ->join('tags', 'tags.id', '=', 'tag_transaction.tag_id')
            ->join('transactions', 'transactions.id', '=', 'tag_transaction.transaction_id')
            ->where('tags.organization_id', $organization->id)
            ->orderBy('tags.name')
            ->get(['transactions.client_id', 'tags.name'])
            ->each(function ($row) use (&$tags) {
                $tags[$row->client_id][] = $row->name;
            });

        return response()->json([
            'tags' => (object) $tags,
            'with_files' => Transaction::query()
                ->where('organization_id', $organization->id)
                ->whereHas('attachments')
                ->pluck('client_id')
                ->values(),
            'all_tags' => $organization->tags()->orderBy('name')->pluck('name')->values(),
        ]);
    }

    public function store(Request $request, string $transaction): JsonResponse
    {
        $validated = $request->validate(['name' => ['required', 'string', 'max:'.Tag::MAX_LENGTH * 2]]);
        $entry = $this->entry($this->user($request), $transaction);

        (new TagEntry)->add($entry, $validated['name']);

        return response()->json(['data' => $entry->tags()->pluck('name')->values()], 201);
    }

    public function destroy(Request $request, string $transaction, string $name): JsonResponse
    {
        $entry = $this->entry($this->user($request), $transaction);
        $tag = $entry->tags()->where('name', Tag::normalize($name))->first();

        if ($tag !== null) {
            (new TagEntry)->remove($entry, $tag->id);
        }

        return response()->json(['data' => $entry->tags()->pluck('name')->values()]);
    }

    private function entry(User $user, string $clientId): Transaction
    {
        return $user->transactions()->where('client_id', $clientId)->firstOrFail();
    }
}
