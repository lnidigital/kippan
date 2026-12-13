<?php

use App\Actions\Tallora\PostBillComment;
use App\Actions\Tallora\PostComment;
use App\Models\BillRule as BillRuleModel;
use App\Models\BillRuleComment;
use App\Tallora\Data\BillRule;
use App\Tallora\Mentions;
use App\Tallora\Format;
use App\Tallora\Ledger;
use App\Tallora\Recurring\RuleHistory;
use App\Tallora\Today;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * A recurring rule's details: what it is, when it falls next, and the
 * entries that look like its past charges.
 *
 * Opened with the `open-bill` browser event and the rule's app id.
 */
new class extends Component {
    public ?string $ruleId = null;

    public string $comment = '';

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger(Auth::user());
    }

    #[On('open-bill')]
    public function open(string $id): void
    {
        unset($this->ledger, $this->comments);
        $this->ruleId = $id;
        $this->reset('comment');
        $this->resetValidation();

        if ($this->rule() !== null) {
            Flux::modal('bill')->show();
        }
    }

    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger);
    }

    /** The rule's stored row, only ever one of this organization's. */
    private function model(): ?BillRuleModel
    {
        return $this->ruleId === null ? null : BillRuleModel::query()
            ->where('organization_id', Auth::user()->organization()->id)
            ->where('client_id', $this->ruleId)
            ->first();
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, BillRuleComment> */
    #[Computed]
    public function comments(): \Illuminate\Database\Eloquent\Collection
    {
        return $this->model()?->comments()->with('user:id,name')->oldest()->oldest('id')->get() ?? new \Illuminate\Database\Eloquent\Collection;
    }

    public function addComment(): void
    {
        $this->comment = trim($this->comment);
        $this->validate(['comment' => ['required', 'string', 'max:'.PostComment::MAX_LENGTH]], [], ['comment' => __('comment')]);

        $rule = $this->model();

        if ($rule === null) {
            return;
        }

        [, $emailed] = (new PostBillComment)->handle(Auth::user(), $rule, $this->comment);

        if ($emailed !== []) {
            Flux::toast(text: __('Emailed :names.', ['names' => implode(', ', $emailed)]));
        }

        $this->reset('comment');
        unset($this->comments);
    }

    public function deleteComment(int $id): void
    {
        $this->model()?->comments()->where('user_id', Auth::id())->whereKey($id)->delete();
        unset($this->comments);
    }

    public function rule(): ?BillRule
    {
        foreach ($this->ledger->bills() as $rule) {
            if ($rule->id === $this->ruleId) {
                return $rule;
            }
        }

        return null;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = auth()->user()->organization()->currency_symbol;
    $rule = $this->rule();
    $history = new RuleHistory($ledger);
    $charges = $rule ? $history->charges($rule) : [];
    $next = $rule ? $history->nextDates($rule) : [];
    $chargedTotal = array_sum(array_map(fn ($t) => $t->amountCents, $charges));
    // Only when open: Today renders this window closed on every load.
    $people = $rule ? auth()->user()->organization()->users()->get() : collect();
    $mentionable = $rule ? Mentions::names($people->where('id', '!=', auth()->id())) : [];
    $zone = auth()->user()->timezone ?: config('app.timezone');
@endphp

<div>
    <flux:modal name="bill" class="w-full max-w-lg" data-test="bill-modal">
        @if ($rule)
            <div class="space-y-5">
                <div>
                    <flux:heading size="lg">{{ $rule->name }}</flux:heading>
                    <flux:text class="mt-1">
                        {{ $rule->paused ? __('Paused') : RuleHistory::cadenceText($rule) }}
                        · {{ $rule->amountCents < 0 ? __('going out') : __('coming in') }}
                    </flux:text>
                </div>

                <div @class(['text-3xl font-bold tabular-nums', 'text-emerald-600 dark:text-emerald-400' => $rule->amountCents > 0])>
                    {{ Format::money($rule->amountCents, $symbol, true) }}
                </div>

                <dl class="divide-y divide-zinc-100 text-sm dark:divide-zinc-800">
                    @foreach ([
                        __('Next') => $next === [] ? __('None scheduled') : implode(', ', array_map(fn ($d) => Format::shortDate($d), $next)),
                        __('Account') => $ledger->account($rule->accountId)?->name ?? '—',
                        __('Category') => $ledger->category($rule->categoryId)?->name ?? __('Uncategorized'),
                        __('Since') => Format::fullDate($rule->startsOn),
                    ] + ($rule->endsOn ? [__('Ends') => Format::fullDate($rule->endsOn)] : []) as $label => $value)
                        <div class="flex justify-between gap-4 py-2">
                            <dt class="text-zinc-500 dark:text-zinc-400">{{ $label }}</dt>
                            <dd class="text-right font-medium" data-test="bill-{{ \Illuminate\Support\Str::slug($label) }}">{{ $value }}</dd>
                        </div>
                    @endforeach
                </dl>

                <section data-test="bill-history">
                    <div class="flex items-baseline justify-between">
                        <flux:heading size="sm">{{ __('Previous charges') }}</flux:heading>
                        @if ($charges !== [])
                            <span class="text-xs text-zinc-500 dark:text-zinc-400">
                                {{ __(':count, averaging :avg', ['count' => Format::plural(count($charges), 'charge'), 'avg' => Format::money(intdiv(abs($chargedTotal), count($charges)), $symbol)]) }}
                            </span>
                        @endif
                    </div>

                    @if ($charges === [])
                        <flux:text class="mt-2 text-sm">{{ __('No past entries look like this one yet. When it is charged, enter or import it and it shows here.') }}</flux:text>
                    @else
                        <div class="mt-1 max-h-64 divide-y divide-zinc-100 overflow-y-auto dark:divide-zinc-800">
                            @foreach ($charges as $t)
                                <button type="button" class="block w-full text-left" wire:key="charge-{{ $t->id }}"
                                    x-on:click="$flux.modal('bill').close(); $dispatch('open-entry', { id: {{ \Illuminate\Support\Js::from($t->id) }} })"
                                    data-test="bill-charge">
                                    <x-ledger.row
                                        :title="Format::fullDate($t->date)"
                                        :subtitle="$t->note !== '' ? $t->note : $ledger->categoryName($t->categoryId)"
                                        :cents="$t->amountCents"
                                        :symbol="$symbol"
                                        :hue="$ledger->category($t->categoryId)?->hueIndex"
                                    />
                                </button>
                            @endforeach
                        </div>
                        @if (($last = $charges[0]->amountCents) !== $rule->amountCents)
                            <flux:callout variant="warning" icon="exclamation-triangle" class="mt-3" data-test="bill-price-changed">
                                <flux:callout.text>
                                    {{ __('The last charge was :last, but this rule expects :expected. Update it on Recurring so the forecast is right.', ['last' => Format::money(abs($last), $symbol), 'expected' => Format::money(abs($rule->amountCents), $symbol)]) }}
                                </flux:callout.text>
                            </flux:callout>
                        @endif
                    @endif
                </section>

                <div class="space-y-3" data-test="bill-comments">
                    <flux:heading size="sm">{{ __('Comments') }}</flux:heading>
                    @if ($this->comments->isNotEmpty())
                        <ul class="max-h-60 space-y-2 overflow-y-auto">
                            @foreach ($this->comments as $c)
                                <li class="rounded-lg bg-zinc-50 px-3 py-2 dark:bg-zinc-800/60" wire:key="bill-comment-{{ $c->id }}" data-test="bill-comment">
                                    <div class="flex items-center justify-between gap-2 text-xs text-zinc-500 dark:text-zinc-400">
                                        <span title="{{ $c->created_at?->setTimezone($zone)->format('j F Y, g:i a') }}">@if ($c->user_id !== auth()->id())<span class="inline-flex items-center gap-1 align-middle"><flux:avatar size="xs" circle :name="$c->user?->name ?? '?'" :initials="$c->user?->initials() ?? '?'" :src="$c->user?->avatarUrl()" /><span class="font-medium text-zinc-700 dark:text-zinc-300">{{ $c->user?->name ?? __('Someone') }}</span></span> · @endif{{ $c->created_at === null || $c->created_at->gt(now()->subMinute()) ? __('Just now') : $c->created_at->diffForHumans() }}</span>
                                        @if ($c->user_id === auth()->id())
                                            <button type="button" class="hover:text-red-600" wire:click="deleteComment({{ $c->id }})" wire:confirm="{{ __('Delete this comment?') }}" data-test="bill-comment-delete">{{ __('Delete') }}</button>
                                        @endif
                                    </div>
                                    <p class="mt-1 text-sm whitespace-pre-line break-words">{{ Mentions::highlight($c->body, $people) }}</p>
                                </li>
                            @endforeach
                        </ul>
                    @endif
                    <x-ledger.comment-box :names="$mentionable" model="comment" action="addComment" test="bill" />
                    <flux:error name="comment" />
                    @if ($mentionable !== [])
                        <flux:text class="text-xs">{{ __('Mention someone with @ and they get an email, unless they turned those off.') }}</flux:text>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    <flux:text class="text-xs">{{ __('Matched by name, account and date, so an entry can be missed or included by mistake.') }}</flux:text>
                    <flux:spacer />
                    <flux:button :href="route('ledger.bills')" wire:navigate size="sm" data-test="bill-manage">{{ __('Edit on Recurring') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
