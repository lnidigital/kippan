<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\EditComment;
use App\Actions\Tallora\PostComment;
use App\Models\Transaction;
use App\Models\TransactionComment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Comments on an entry, @mentions, and the "needs a look" flag, for the app.
 * Entries are addressed by the id the app gave them.
 */
class CommentController extends ApiController
{
    /**
     * The entry's comments, oldest first, with who can be mentioned and
     * whether it is waiting for an answer.
     */
    public function index(Request $request, string $transaction): JsonResponse
    {
        $user = $this->user($request);
        $entry = $this->entry($user, $transaction);

        return response()->json([
            'data' => $entry->comments()->with('user:id,name')->oldest()->oldest('id')->get()
                ->map(fn (TransactionComment $c) => $this->comment($c, $user))->values(),
            'needs_look' => $this->needsLook($entry, $user),
            'people' => PostComment::others($user)->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ]);
    }

    public function store(Request $request, string $transaction): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $entry = $this->entry($user, $transaction);

        [$comment, $emailed] = (new PostComment)->handle($user, $entry, $validated['body']);

        return response()->json([
            'data' => $this->comment($comment->load('user:id,name'), $user),
            'emailed' => $emailed,
            'needs_look' => $this->needsLook($entry->refresh(), $user),
        ], 201);
    }

    /** Only the author can delete a comment. */
    /** Changes the text of one of your own comments. */
    public function update(Request $request, int $comment, EditComment $edit): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $model = TransactionComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('transaction', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->firstOrFail();

        $edit->handle($user, $model, $validated['body']);

        return response()->json([
            'data' => $this->comment($model->refresh()->load('user:id,name'), $user),
            'needs_look' => $this->needsLook($model->transaction->refresh(), $user),
        ]);
    }

    public function destroy(Request $request, int $comment): Response
    {
        $user = $this->user($request);

        TransactionComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('transaction', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->delete();

        return response()->noContent();
    }

    /** Flags the entry as needing a look, or marks it answered. */
    public function flag(Request $request, string $transaction): JsonResponse
    {
        $validated = $request->validate(['needs_look' => ['required', 'boolean']]);
        $user = $this->user($request);
        $entry = $this->entry($user, $transaction);

        $entry->flagForLook($validated['needs_look'] ? $user : null);

        return response()->json(['needs_look' => $this->needsLook($entry, $user)]);
    }

    /**
     * Every entry waiting for an answer, oldest question first, with its
     * latest comment: Today's "Needs a look".
     */
    public function open(Request $request): JsonResponse
    {
        $user = $this->user($request);

        $entries = $user->transactions()
            ->whereNotNull('needs_look_at')
            ->with(['needsLookBy:id,name', 'comments' => fn ($q) => $q->latest()->latest('id')->with('user:id,name')])
            ->oldest('needs_look_at')
            ->get();

        return response()->json(['data' => $entries->map(function (Transaction $t) use ($user) {
            $last = $t->comments->first();

            return [
                'transaction_id' => $t->client_id,
                ...$this->needsLook($t, $user) ?? [],
                'last_comment' => $last === null ? null : ['author' => $last->user->name ?? null, 'body' => $last->body],
            ];
        })->values()]);
    }

    private function entry(User $user, string $clientId): Transaction
    {
        return $user->transactions()->where('client_id', $clientId)->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function comment(TransactionComment $c, User $viewer): array
    {
        return [
            'id' => $c->id,
            'body' => $c->body,
            'author' => $c->user->name ?? null,
            'author_avatar' => $c->user?->apiAvatarUrl(),
            'mine' => $c->user_id === $viewer->id,
            'created_at' => $c->created_at?->toIso8601String(),
            'edited' => $c->updated_at !== null && $c->created_at !== null && $c->updated_at->gt($c->created_at->copy()->addSeconds(5)),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function needsLook(Transaction $t, User $viewer): ?array
    {
        if ($t->needs_look_at === null) {
            return null;
        }

        return [
            'asked_by' => $t->needsLookBy->name ?? null,
            'mine' => $t->needs_look_by === $viewer->id,
            'asked_at' => $t->needs_look_at->toIso8601String(),
        ];
    }
}
