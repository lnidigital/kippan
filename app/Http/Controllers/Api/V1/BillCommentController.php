<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\EditComment;
use App\Actions\Tallora\PostBillComment;
use App\Actions\Tallora\PostComment;
use App\Models\BillRule;
use App\Models\BillRuleComment;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Comments on a recurring payment, for the app's recurring details screen.
 */
class BillCommentController extends ApiController
{
    public function index(Request $request, string $bill): JsonResponse
    {
        $user = $this->user($request);
        $rule = $this->rule($user, $bill);

        return response()->json([
            'data' => $rule->comments()->with('user:id,name')->oldest()->oldest('id')->get()
                ->map(fn (BillRuleComment $c) => $this->comment($c, $user))->values(),
            'people' => PostComment::others($user)->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ]);
    }

    public function store(Request $request, string $bill): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $rule = $this->rule($user, $bill);

        [$comment, $emailed] = (new PostBillComment)->handle($user, $rule, $validated['body']);

        return response()->json([
            'data' => $this->comment($comment->load('user:id,name'), $user),
            'emailed' => $emailed,
        ], 201);
    }

    /** Only the author can delete a comment. */
    /** Changes the text of one of your own comments. */
    public function update(Request $request, int $comment, EditComment $edit): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $model = BillRuleComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('billRule', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->firstOrFail();

        $edit->handle($user, $model, $validated['body']);

        return response()->json(['data' => $this->comment($model->refresh()->load('user:id,name'), $user)]);
    }

    public function destroy(Request $request, int $comment): Response
    {
        $user = $this->user($request);

        BillRuleComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('billRule', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->delete();

        return response()->noContent();
    }

    private function rule(User $user, string $clientId): BillRule
    {
        return BillRule::query()
            ->where('organization_id', $user->organization()->id)
            ->where('client_id', $clientId)
            ->firstOrFail();
    }

    /**
     * @return array<string, mixed>
     */
    private function comment(BillRuleComment $c, User $viewer): array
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
}
