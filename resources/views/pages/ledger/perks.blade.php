<?php

use App\Actions\Tallora\PostComment;
use App\Actions\Tallora\PostPerkComment;
use App\Enums\AccountKind;
use App\Livewire\LedgerComponent;
use App\Actions\Tallora\EditComment;
use App\Models\CardPerk;
use App\Models\CardPerkComment;
use App\Tallora\Mentions;
use Flux\Flux;
use Livewire\Attributes\Url;
use App\Tallora\Format;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Perks\PerkText;
use Illuminate\Support\Collection;
use Livewire\Attributes\Computed;
use Livewire\Attributes\Title;

new #[Title('Perks')] class extends LedgerComponent {
    /** Sees hidden categories: a credit is used by any spending on the card. */
    protected bool $withHidden = true;

    /** The perk open in the details window; in the address so a link can open it. */
    #[Url(as: 'perk')]
    public ?int $perkId = null;

    public string $comment = '';

    public function mount(): void
    {
        if ($this->perkId !== null && $this->shown() !== null) {
            Flux::modal('perk-detail')->show();
        } else {
            $this->perkId = null;
        }
    }

    public function show(int $id): void
    {
        $this->perkId = $id;
        $this->reset('comment');
        $this->resetErrorBag();
        unset($this->comments);

        if ($this->shown() !== null) {
            Flux::modal('perk-detail')->show();
        }
    }

    public function closed(): void
    {
        $this->perkId = null;
    }

    /** The open perk, only ever one of this organization's. */
    public function shown(): ?CardPerk
    {
        return $this->perkId === null ? null : $this->perks->firstWhere('id', $this->perkId);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, CardPerkComment> */
    #[Computed]
    public function comments(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->shown()?->comments()->with('user:id,name')->oldest()->oldest('id')->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    public function addComment(): void
    {
        $this->comment = trim($this->comment);
        $this->validate(['comment' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]], [], ['comment' => __('comment')]);

        $perk = $this->shown();

        if ($perk === null) {
            return;
        }

        [, $emailed] = (new PostPerkComment)->handle($this->user(), $perk, $this->comment);

        if ($emailed !== []) {
            Flux::toast(text: __('Emailed :names.', ['names' => implode(', ', $emailed)]));
        }

        $this->reset('comment');
        unset($this->comments);
    }

    /**
     * "Show on Today": off means Not interested, for everyone in the
     * organization. The credit stays listed here either way.
     */
    public function setOnToday(bool $on): void
    {
        $perk = $this->shown();

        if ($perk === null) {
            return;
        }

        $perk->hideFromToday($this->user(), hidden: ! $on);
        unset($this->perks, $this->credits);
    }

    public ?int $editingCommentId = null;

    public string $editingCommentBody = '';

    public function startEditComment(int $id): void
    {
        $comment = $this->ownComment($id);

        if ($comment !== null) {
            $this->editingCommentId = $comment->id;
            $this->editingCommentBody = $comment->body;
            $this->resetErrorBag('editingCommentBody');
        }
    }

    public function cancelEditComment(): void
    {
        $this->reset('editingCommentId', 'editingCommentBody');
    }

    public function saveEditComment(EditComment $edit): void
    {
        $comment = $this->editingCommentId !== null ? $this->ownComment($this->editingCommentId) : null;

        if ($comment !== null) {
            try {
                $edit->handle($this->user(), $comment, $this->editingCommentBody);
            } catch (\Illuminate\Validation\ValidationException $e) {
                $this->addError('editingCommentBody', (string) collect($e->errors())->flatten()->first());

                return;
            }
        }

        $this->cancelEditComment();
        unset($this->comments);
    }

    protected function ownComment(int $id): ?CardPerkComment
    {
        return $this->shown()?->comments()->where('user_id', $this->user()->id)->whereKey($id)->first();
    }

    public function deleteComment(int $id): void
    {
        if ($this->shown() !== null) {
            $this->shown()->comments()->where('user_id', $this->user()->id)->whereKey($id)->delete();
        }

        unset($this->comments);
    }

    /** @return Collection<int, CardPerk> */
    #[Computed]
    public function perks(): Collection
    {
        return $this->user()->organization()->cardPerks()->orderBy('name')->get();
    }

    /**
     * Every credit, the ones about to reset with money left first.
     *
     * @return list<\App\Tallora\Perks\CreditState>
     */
    #[Computed]
    public function credits(): array
    {
        $states = CreditTracker::states($this->ledger, $this->perks->where('kind', 'credit'));
        usort($states, fn ($a, $b) => [! $a->endingSoon(), $a->daysLeft] <=> [! $b->endingSoon(), $b->daysLeft]);

        return $states;
    }

    public function describe(CardPerk $perk): string
    {
        return PerkText::describe($perk, $this->ledger, $this->symbol());
    }
}; ?>

@php
    $symbol = $this->symbol();
    $byCard = $this->perks->groupBy('account_client_id');
    $cards = array_values(array_filter($this->ledger->accounts(), fn ($a) => $a->kind === AccountKind::Card && $byCard->has($a->id)));
    $kindLabel = ['credit' => __('Credit'), 'reward' => __('Reward'), 'fee' => __('Annual fee')];
    $shown = $this->shown();
    $state = $shown?->kind === 'credit' ? collect($this->credits)->first(fn ($c) => $c->perk->id === $shown->id) : null;
    $shownCard = $shown ? $this->ledger->account($shown->account_client_id) : null;
    $people = auth()->user()->organization()->users()->get();
    $mentionable = Mentions::names($people->where('id', '!=', auth()->id()));
    $zone = auth()->user()->timezone ?: config('app.timezone');
@endphp

<div class="mx-auto flex w-full max-w-3xl flex-col gap-8" data-test="perks-page">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <flux:heading size="xl">{{ __('Perks') }}</flux:heading>
        <flux:button size="sm" icon="cog-6-tooth" :href="route('ledger.perks')" wire:navigate data-test="perks-manage">{{ __('Manage card perks') }}</flux:button>
    </div>

    @if ($this->perks->isEmpty())
        <flux:card data-test="perks-empty">
            <flux:heading>{{ __('No card perks yet') }}</flux:heading>
            <flux:text class="mt-1">{{ __('Add your cards\' rewards, credits and fees, and Kippan tracks how much of each credit you have used.') }}</flux:text>
            <flux:button class="mt-4" variant="primary" size="sm" :href="route('ledger.perks')" wire:navigate>{{ __('Set up card perks') }}</flux:button>
        </flux:card>
    @endif

    @if ($this->credits !== [])
        <section>
            <flux:heading size="lg" class="mb-1">{{ __('Credits this period') }}</flux:heading>
            <flux:text class="mb-3">{{ __('Matched from spending on each card: by the merchant in the entry\'s note, or by category.') }}</flux:text>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($this->credits as $c)
                    <button type="button" class="block w-full py-3 text-left" wire:click="show({{ $c->perk->id }})" wire:key="credit-{{ $c->perk->id }}" data-test="perks-credit">
                        <div class="flex items-baseline justify-between gap-3">
                            <div class="min-w-0">
                                <div class="flex items-center gap-2">
                                    <span class="truncate font-medium">{{ $c->perk->name }}</span>
                                    @if ($c->endingSoon())
                                        <flux:badge size="sm" color="amber">{{ $c->daysLeft === 0 ? __('Ends today') : __('Ends in :n days', ['n' => $c->daysLeft]) }}</flux:badge>
                                    @endif
                                    @if ($c->perk->hiddenFromToday())
                                        <flux:badge size="sm" color="zinc" icon="eye-slash" data-test="perks-hidden-badge">{{ __('Not on Today') }}</flux:badge>
                                    @endif
                                </div>
                                <flux:text size="sm">{{ $c->cardName }} · {{ __('resets :date', ['date' => Format::shortDate($c->end->modify('+1 day'))]) }}</flux:text>
                            </div>
                            <div class="shrink-0 text-right">
                                @if ($c->tracked)
                                    <div class="font-semibold tabular-nums">{{ __(':left left', ['left' => Format::money($c->leftCents(), $symbol)]) }}</div>
                                    <flux:text size="sm" class="tabular-nums">{{ __(':used of :amount used', ['used' => Format::money(min($c->usedCents, $c->amountCents()), $symbol), 'amount' => Format::money($c->amountCents(), $symbol)]) }}</flux:text>
                                @else
                                    <flux:text size="sm">{{ __('Add a merchant or category to track it') }}</flux:text>
                                @endif
                            </div>
                        </div>
                        @if ($c->tracked)
                            <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700">
                                <div class="h-full rounded-full {{ $c->fraction() >= 1 ? 'bg-emerald-500' : 'bg-indigo-500' }}" style="width: {{ round($c->fraction() * 100) }}%"></div>
                            </div>
                        @endif
                    </button>
                @endforeach
            </flux:card>
        </section>
    @endif

    @foreach ($cards as $card)
        <section wire:key="card-{{ $card->id }}" data-test="perks-card">
            <flux:heading size="lg" class="mb-3 flex items-center gap-2"><flux:icon.credit-card class="size-5 text-zinc-400" /> {{ $card->name }}</flux:heading>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach (['credit', 'reward', 'fee'] as $kind)
                    @foreach ($byCard->get($card->id)->where('kind', $kind) as $perk)
                        <button type="button" class="flex w-full items-center justify-between gap-3 py-3 text-left" wire:click="show({{ $perk->id }})" wire:key="perk-{{ $perk->id }}" data-test="perks-row">
                            <div class="min-w-0">
                                <div class="truncate font-medium">{{ $perk->name }}</div>
                                <flux:text size="sm" class="truncate">{{ $this->describe($perk) }}</flux:text>
                            </div>
                            <flux:badge size="sm" :color="match ($kind) { 'credit' => 'indigo', 'reward' => 'emerald', default => 'zinc' }">{{ $kindLabel[$kind] }}</flux:badge>
                        </button>
                    @endforeach
                @endforeach
            </flux:card>
        </section>
    @endforeach

    {{-- One perk: what it is, how much of a credit is used, and comments. --}}
    <flux:modal name="perk-detail" class="w-full max-w-lg" wire:close="closed" data-test="perk-detail">
        @if ($shown)
            <div class="space-y-5">
                <div>
                    <div class="flex items-center gap-2">
                        <flux:heading size="lg">{{ $shown->name }}</flux:heading>
                        <flux:badge size="sm" :color="match ($shown->kind) { 'credit' => 'indigo', 'reward' => 'emerald', default => 'zinc' }">{{ $kindLabel[$shown->kind] ?? '' }}</flux:badge>
                    </div>
                    <flux:text class="mt-1">{{ $shownCard?->name }} · {{ $this->describe($shown) }}</flux:text>
                </div>

                @if ($state && $state->tracked)
                    <div data-test="perk-detail-credit">
                        <div class="flex items-baseline justify-between">
                            <span class="text-2xl font-semibold tabular-nums">{{ __(':left left', ['left' => Format::money($state->leftCents(), $symbol)]) }}</span>
                            <flux:text size="sm" class="tabular-nums">{{ __(':used of :amount used', ['used' => Format::money(min($state->usedCents, $state->amountCents()), $symbol), 'amount' => Format::money($state->amountCents(), $symbol)]) }}</flux:text>
                        </div>
                        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700">
                            <div class="h-full rounded-full {{ $state->fraction() >= 1 ? 'bg-emerald-500' : 'bg-indigo-500' }}" style="width: {{ round($state->fraction() * 100) }}%"></div>
                        </div>
                        <flux:text size="sm" class="mt-2">
                            {{ __('This period: :from – :to. Resets :date.', ['from' => Format::shortDate($state->start), 'to' => Format::shortDate($state->end), 'date' => Format::shortDate($state->end->modify('+1 day'))]) }}
                            @if ($state->endingSoon())
                                <span class="text-amber-600 dark:text-amber-400">{{ $state->daysLeft === 0 ? __('Ends today.') : __('Ends in :n days.', ['n' => $state->daysLeft]) }}</span>
                            @endif
                        </flux:text>
                    </div>

                    <div>
                        <flux:heading size="sm" class="mb-2">{{ __('Used by') }}</flux:heading>
                        @if ($state->matched === [])
                            <flux:text size="sm">{{ __('No matching spending on this card yet this period.') }}</flux:text>
                        @else
                            <div class="divide-y divide-zinc-100 rounded-lg border border-zinc-200 dark:divide-zinc-700 dark:border-zinc-700">
                                @foreach (array_reverse($state->matched) as $txnId)
                                    @php
                                        $t = $this->ledger->txn($txnId);
                                    @endphp
                                    @if ($t)
                                        <button type="button" class="flex w-full items-center justify-between gap-3 px-3 py-2 text-left text-sm" x-on:click="$dispatch('open-entry', { id: @js($t->id) })" wire:key="used-{{ $t->id }}" data-test="perk-detail-used">
                                            <span class="min-w-0 truncate">{{ $t->note !== '' ? $t->note : $this->ledger->categoryName($t->categoryId) }} <span class="text-zinc-400">· {{ Format::shortDate($t->date) }}</span></span>
                                            <span class="shrink-0 tabular-nums">{{ Format::money(abs($t->amountCents), $symbol) }}</span>
                                        </button>
                                    @endif
                                @endforeach
                            </div>
                        @endif
                    </div>
                @elseif ($state)
                    <flux:text>{{ __('Add a merchant or category to this credit under Manage card perks, and Kippan tracks how much of it you have used.') }}</flux:text>
                @endif

                @if ($shown->kind === 'credit')
                    <div class="rounded-lg border border-zinc-200 p-3 dark:border-zinc-700" data-test="perk-detail-today">
                        <flux:switch
                            :label="__('Show on Today')"
                            :checked="! $shown->hiddenFromToday()"
                            x-on:change="$wire.setOnToday($event.target.checked)"
                            data-test="perk-detail-today-switch"
                        />
                        <flux:text size="sm" class="mt-1">
                            @if ($shown->hiddenFromToday())
                                {{ __(':who marked this Not interested :when. It stays off Today for everyone in :org, but you will always find it here.', ['who' => $shown->today_hidden_by === auth()->id() ? __('You') : ($shown->todayHiddenBy?->name ?? __('Someone')), 'when' => $shown->today_hidden_at->diffForHumans(), 'org' => auth()->user()->organization()->name]) }}
                            @else
                                {{ __('Today reminds everyone in :org when this credit is about to reset with money left.', ['org' => auth()->user()->organization()->name]) }}
                            @endif
                        </flux:text>
                    </div>
                @endif

                @if ($shown->notes)
                    <div>
                        <flux:heading size="sm" class="mb-1">{{ __('Notes') }}</flux:heading>
                        <flux:text class="whitespace-pre-line">{{ $shown->notes }}</flux:text>
                    </div>
                @endif

                <div class="space-y-3" data-test="perk-comments">
                    <flux:heading size="sm">{{ __('Comments') }}</flux:heading>
                    @if ($this->comments->isNotEmpty())
                        <ul class="max-h-60 space-y-2 overflow-y-auto">
                            @foreach ($this->comments as $c)
                                <x-ledger.comment-item :c="$c" :people="$people" :zone="$zone" :editing="$editingCommentId === $c->id" test="perk" />
                            @endforeach
                        </ul>
                    @endif
                    <x-ledger.comment-box :names="$mentionable" model="comment" action="addComment" test="perk" />
                    <flux:error name="comment" />
                    @if ($mentionable !== [])
                        <flux:text class="text-xs">{{ __('Mention someone with @ and they get an email, unless they turned those off.') }}</flux:text>
                    @endif
                </div>

                <div class="flex justify-between">
                    <flux:button size="sm" variant="ghost" icon="pencil" :href="route('ledger.perks')" wire:navigate>{{ __('Edit on Manage card perks') }}</flux:button>
                    <flux:modal.close><flux:button variant="primary">{{ __('Close') }}</flux:button></flux:modal.close>
                </div>
            </div>
        @endif
    </flux:modal>

    <livewire:ledger.entry-form wire:key="entry-form" />
</div>
