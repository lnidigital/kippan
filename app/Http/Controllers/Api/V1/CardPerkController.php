<?php

namespace App\Http\Controllers\Api\V1;

use App\Actions\Tallora\EditComment;
use App\Actions\Tallora\PostComment;
use App\Actions\Tallora\PostPerkComment;
use App\Models\CardPerk;
use App\Models\CardPerkComment;
use App\Models\User;
use App\Tallora\Day;
use App\Tallora\Ledger;
use App\Tallora\Perks\CreditState;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Perks\PerkText;
use App\Tallora\Today;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;

/**
 * Card perks for the app: shown, not edited (that is on the website), with
 * comments and the "Not interested" switch for Today.
 */
class CardPerkController extends ApiController
{
    public function index(Request $request): JsonResponse
    {
        $user = $this->user($request);
        $perks = $user->organization()->cardPerks()->with('todayHiddenBy:id,name')->orderBy('name')->get();
        [$ledger, $states] = $this->states($user, $perks);

        return response()->json([
            'data' => $perks->map(fn (CardPerk $p) => $this->perk($p, $ledger, $states[$p->id] ?? null, $user))->values(),
        ]);
    }

    public function show(Request $request, int $perk): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->find($user, $perk);
        [$ledger, $states] = $this->states($user, [$model]);
        $state = $states[$model->id] ?? null;

        $usedBy = [];
        foreach (array_reverse($state->matched ?? []) as $id) {
            $t = $ledger->txn($id);
            if ($t !== null) {
                $usedBy[] = [
                    'id' => $t->id,
                    'note' => $t->note !== '' ? $t->note : $ledger->categoryName($t->categoryId),
                    'date' => Day::encode($t->date),
                    'amount_cents' => abs($t->amountCents),
                ];
            }
        }

        return response()->json([
            'data' => $this->perk($model, $ledger, $state, $user) + ['used_by' => $usedBy],
        ]);
    }

    /** "Not interested" (show: false) or back on Today, for the whole organization. */
    public function today(Request $request, int $perk): JsonResponse
    {
        $validated = $request->validate(['show' => ['required', 'boolean']]);
        $user = $this->user($request);
        $model = $this->find($user, $perk);

        $model->hideFromToday($user, hidden: ! $validated['show']);

        return response()->json(['hidden_from_today' => $model->hiddenFromToday()]);
    }

    public function comments(Request $request, int $perk): JsonResponse
    {
        $user = $this->user($request);
        $model = $this->find($user, $perk);

        return response()->json([
            'data' => $model->comments()->with('user:id,name')->oldest()->oldest('id')->get()
                ->map(fn (CardPerkComment $c) => $this->comment($c, $user))->values(),
            'people' => PostComment::others($user)->map(fn (User $p) => ['id' => $p->id, 'name' => $p->name])->values(),
        ]);
    }

    public function storeComment(Request $request, int $perk): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $model = $this->find($user, $perk);

        [$comment, $emailed] = (new PostPerkComment)->handle($user, $model, $validated['body']);

        return response()->json([
            'data' => $this->comment($comment->load('user:id,name'), $user),
            'emailed' => $emailed,
        ], 201);
    }

    /** Only the author can delete a comment. */
    /** Changes the text of one of your own comments. */
    public function updateComment(Request $request, int $comment, EditComment $edit): JsonResponse
    {
        $validated = $request->validate(['body' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]]);
        $user = $this->user($request);
        $model = CardPerkComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('cardPerk', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->firstOrFail();

        $edit->handle($user, $model, $validated['body']);

        return response()->json(['data' => $this->comment($model->refresh()->load('user:id,name'), $user)]);
    }

    public function destroyComment(Request $request, int $comment): Response
    {
        $user = $this->user($request);

        CardPerkComment::query()
            ->whereKey($comment)
            ->where('user_id', $user->id)
            ->whereHas('cardPerk', fn ($q) => $q->where('organization_id', $user->organization()->id))
            ->delete();

        return response()->noContent();
    }

    private function find(User $user, int $id): CardPerk
    {
        return $user->organization()->cardPerks()->with('todayHiddenBy:id,name')->findOrFail($id);
    }

    /**
     * A credit is used by any spending on the card, hidden categories too.
     *
     * @param  iterable<CardPerk>  $perks
     * @return array{Ledger, array<int, CreditState>}
     */
    private function states(User $user, iterable $perks): array
    {
        $ledger = Today::ledger($user, withHidden: true);
        $states = [];
        foreach (CreditTracker::states($ledger, $perks) as $state) {
            $states[$state->perk->id] = $state;
        }

        return [$ledger, $states];
    }

    /**
     * @return array<string, mixed>
     */
    private function perk(CardPerk $p, Ledger $ledger, ?CreditState $state, User $viewer): array
    {
        return [
            'id' => $p->id,
            'kind' => $p->kind,
            'name' => $p->name,
            'card_id' => $p->account_client_id,
            'card_name' => $ledger->account($p->account_client_id)->name ?? null,
            'description' => PerkText::describe($p, $ledger, $viewer->organization()->currency_symbol),
            'notes' => $p->notes,
            'hidden_from_today' => $p->hiddenFromToday(),
            'hidden_by' => $p->today_hidden_by === null ? null : ($p->today_hidden_by === $viewer->id ? 'You' : ($p->todayHiddenBy->name ?? null)),
            'hidden_at' => $p->today_hidden_at === null ? null : Carbon::parse($p->today_hidden_at)->toIso8601String(),
            'credit' => $state === null ? null : [
                'tracked' => $state->tracked,
                'amount_cents' => $state->amountCents(),
                'used_cents' => min($state->usedCents, $state->amountCents()),
                'left_cents' => $state->leftCents(),
                'start' => Day::encode($state->start),
                'end' => Day::encode($state->end),
                'resets_on' => Day::encode($state->end->modify('+1 day')),
                'days_left' => $state->daysLeft,
                'ending_soon' => $state->endingSoon(),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function comment(CardPerkComment $c, User $viewer): array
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
