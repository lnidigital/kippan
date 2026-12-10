<?php

use App\Tallora\Format;
use Flux\Flux;
use App\Tallora\Ledger;
use App\Tallora\Perks\CreditTracker;
use App\Tallora\Today;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The web's Today: the app's Today tab laid out for a desktop. Every figure
 * comes from the same engine the app uses (see CashflowParityTest).
 */
new #[Title('Today')] class extends Component {
    /** An entry to open on arrival, from a mention email's link. */
    public ?string $openEntry = null;

    public function mount(): void
    {
        $entry = request()->query('entry');
        $this->openEntry = is_string($entry) && $entry !== '' ? $entry : null;
    }

    /**
     * Entries someone asked about and nobody has answered, oldest question first.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, \App\Models\Transaction>
     */
    #[Computed]
    public function needsLook(): \Illuminate\Database\Eloquent\Collection
    {
        return Auth::user()->transactions()
            ->whereNotNull('needs_look_at')
            ->with(['needsLookBy:id,name', 'comments' => fn ($q) => $q->latest()->latest('id')->with('user:id,name')])
            ->oldest('needs_look_at')
            ->get();
    }

    /**
     * Card credits with money left and the reset close.
     *
     * @return list<\App\Tallora\Perks\CreditState>
     */
    #[Computed]
    public function creditsEnding(): array
    {
        // Not the ones someone marked "Not interested": those stay on Perks.
        $perks = Auth::user()->organization()->cardPerks()->where('kind', 'credit')->whereNull('today_hidden_at')->get();

        if ($perks->isEmpty()) {
            return [];
        }

        // A credit is used by any spending on the card, hidden categories too.
        $ending = array_values(array_filter(
            CreditTracker::states(Today::ledger(Auth::user(), withHidden: true), $perks),
            fn ($c) => $c->endingSoon(),
        ));
        // Soonest first, so the three shown are the most urgent.
        usort($ending, fn ($a, $b) => $a->daysLeft <=> $b->daysLeft);

        return $ending;
    }

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger(Auth::user());
    }

    #[Computed]
    public function symbol(): string
    {
        return Auth::user()->organization()->currency_symbol;
    }

    /**
     * An entry was saved or deleted: the computed ledger is rebuilt on this request.
     */
    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger, $this->needsLook, $this->creditsEnding);
    }

    /** "Not interested": off Today for everyone in the organization, still on Perks. */
    public function hidePerk(int $id): void
    {
        $perk = Auth::user()->organization()->cardPerks()->find($id);

        if ($perk === null) {
            return;
        }

        $perk->hideFromToday(Auth::user());
        unset($this->creditsEnding);

        Flux::toast(text: __(':name won\'t show on Today again. It is still on Perks.', ['name' => $perk->name]));
    }

    /** The "No budget set yet" card, closed for good. */
    public function dismissNoBudget(): void
    {
        Auth::user()->dismiss('today.no-budget');
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol;
    $today = $ledger->today;
    $safe = $ledger->safeToSpend();
    $period = $ledger->period();
    $dueToday = $ledger->dueToday();
    $comingUp = array_slice($ledger->upcoming(30), 0, 6);
    $logged = array_values(array_filter($ledger->txns(), fn ($t) => $t->date == $today));
    $accounts = $ledger->liveAccounts();
@endphp

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Today') }}</flux:heading>
            <flux:text class="mt-1" data-test="today-date">{{ $today->format('l, j F Y') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" x-on:click="$dispatch('open-entry')" data-test="add-entry">
            {{ __('Add entry') }}
        </flux:button>
    </div>

    {{-- Safe to spend --}}
    @if ($safe === null)
        @unless (auth()->user()->hasDismissed('today.no-budget'))
        <flux:card class="relative space-y-2" data-test="no-budget">
            <flux:button size="sm" variant="subtle" icon="x-mark" class="absolute! end-3 top-3" wire:click="dismissNoBudget" :aria-label="__('Close')" data-test="no-budget-close" />
            <flux:heading size="lg">{{ __('No budget set yet') }}</flux:heading>
            <flux:text>
                {{ __('Kippan works out what you can spend today from the budgets you set for your categories.') }}
            </flux:text>
            <flux:button size="sm" :href="route('budgets')" wire:navigate data-test="set-up-envelopes">{{ __('Set up budgets') }}</flux:button>
        </flux:card>
        @endunless
    @else
        @php $broke = $safe->perDayCents() <= 0; @endphp
        <flux:card class="grid gap-8 md:grid-cols-2">
            <div>
                <div class="text-[11px] font-semibold tracking-[0.16em] text-zinc-500 dark:text-zinc-400">{{ __('SAFE TO SPEND TODAY') }}</div>
                <div @class([
                    'mt-2 text-5xl font-extrabold tabular-nums',
                    'text-[#9B2C1E] dark:text-[#F0A093]' => $broke,
                    'text-zinc-900 dark:text-white' => ! $broke,
                ]) data-test="safe-to-spend">
                    {{ Format::money($safe->perDayCents(), $symbol) }}
                </div>
                <flux:text class="mt-2">
                    @if ($broke)
                        {{ __('Nothing left for the :days to :end', ['days' => Format::plural($safe->daysRemaining, 'day'), 'end' => Format::shortDate($period->end)]) }}
                    @else
                        {{ __('a day for the :days to :end', ['days' => Format::plural($safe->daysRemaining, 'day'), 'end' => Format::shortDate($period->end)]) }}
                    @endif
                </flux:text>
            </div>

            <div class="text-sm" data-test="safe-to-spend-breakdown">
                <div class="mb-2 text-xs font-medium text-zinc-500 dark:text-zinc-400">{{ __('Where that comes from') }}</div>
                @foreach ([
                    [__('Budgeted this period'), $safe->poolCents, false],
                    [__('Spent so far'), $safe->spentCents, true],
                    [__('Bills still to pay'), $safe->committedCents, true],
                ] as [$label, $cents, $subtract])
                    <div class="flex justify-between py-1">
                        <span class="text-zinc-600 dark:text-zinc-300">{{ $label }}</span>
                        <span class="tabular-nums">{{ ($subtract ? '-' : '').Format::money($cents, $symbol) }}</span>
                    </div>
                @endforeach
                <div class="mt-1 flex justify-between border-t border-zinc-200 pt-2 font-semibold dark:border-zinc-700">
                    <span>{{ __('Left for :days', ['days' => Format::plural($safe->daysRemaining, 'day')]) }}</span>
                    <span class="tabular-nums">{{ Format::money($safe->leftCents(), $symbol) }}</span>
                </div>
            </div>
        </flux:card>
    @endif

    @if ($openEntry)
        <div x-init="setTimeout(() => $dispatch('open-entry', { id: {{ \Illuminate\Support\Js::from($openEntry) }} }), 250)"></div>
    @endif

    {{-- Card credits that will go unused unless spent before they reset. --}}
    @if ($this->creditsEnding !== [])
        @php
            $moreCredits = count($this->creditsEnding) - 3;
        @endphp
        <section data-test="credits-ending">
            <div class="mb-2 flex items-baseline justify-between">
                <flux:heading>{{ __('Card credits ending soon') }}</flux:heading>
                <flux:link :href="route('perks')" wire:navigate class="text-xs" data-test="credits-ending-all">{{ $moreCredits > 0 ? __('Card perks · :n more', ['n' => $moreCredits]) : __('Card perks') }}</flux:link>
            </div>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach (array_slice($this->creditsEnding, 0, 3) as $c)
                    <div class="flex items-center gap-1" wire:key="ending-{{ $c->perk->id }}" data-test="credits-ending-row">
                        <a href="{{ route('perks', ['perk' => $c->perk->id]) }}" wire:navigate class="flex min-w-0 flex-1 items-center justify-between gap-3 py-3">
                            <div class="min-w-0">
                                <div class="truncate font-medium">{{ $c->perk->name }}</div>
                                <flux:text size="sm">{{ $c->cardName }} · {{ $c->daysLeft === 0 ? __('ends today') : __('ends in :n days', ['n' => $c->daysLeft]) }}</flux:text>
                            </div>
                            <span class="shrink-0 font-semibold tabular-nums text-amber-600 dark:text-amber-400">{{ __(':left left', ['left' => Format::money($c->leftCents(), $this->symbol)]) }}</span>
                        </a>
                        <flux:dropdown position="bottom" align="end">
                            <flux:button size="sm" variant="ghost" icon="ellipsis-vertical" :aria-label="__('More')" data-test="credits-ending-menu" />
                            <flux:menu>
                                <flux:menu.item icon="eye-slash" wire:click="hidePerk({{ $c->perk->id }})" data-test="credits-ending-hide">{{ __('Not interested') }}</flux:menu.item>
                            </flux:menu>
                        </flux:dropdown>
                    </div>
                @endforeach
            </flux:card>
        </section>
    @endif

    {{-- Questions about entries, waiting for an answer. --}}
    @if ($this->needsLook->isNotEmpty())
        <section data-test="needs-look">
            <div class="mb-2 flex items-baseline justify-between">
                <flux:heading>{{ __('Needs a look') }}</flux:heading>
                <flux:text class="text-xs">{{ Format::plural($this->needsLook->count(), 'question') }}</flux:text>
            </div>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($this->needsLook as $t)
                    @php
                        $last = $t->comments->first();
                        $asker = $t->needs_look_by === auth()->id() ? __('You') : ($t->needsLookBy->name ?? __('Someone'));
                        $ledgerTxn = $ledger->txn($t->client_id);
                        $lookTitle = ($t->note ?? '') !== '' ? $t->note : ($ledgerTxn ? $ledger->categoryName($ledgerTxn->categoryId) : __('Entry'));
                        $lookSubtitle = $asker.' · '.$t->needs_look_at->diffForHumans();
                        if ($last) {
                            $lookSubtitle .= ' · '.($last->user->name ?? '').': '.\Illuminate\Support\Str::limit($last->body, 60);
                        }
                        $lookHue = $ledgerTxn ? $ledger->category($ledgerTxn->categoryId)?->hueIndex : null;
                    @endphp
                    <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-entry', { id: {{ \Illuminate\Support\Js::from($t->client_id) }} })" wire:key="look-{{ $t->id }}" data-test="needs-look-row">
                        <x-ledger.row
                            :title="$lookTitle"
                            :subtitle="$lookSubtitle"
                            :cents="$t->amount_cents"
                            :symbol="$symbol"
                            :neutral="$t->transfer_id !== null"
                            :hue="$lookHue"
                            icon="flag"
                        />
                    </button>
                @endforeach
            </flux:card>
        </section>
    @endif

    {{-- Bills dated today: the allowance leaves them out, so they are listed here instead. --}}
    @if ($dueToday !== [])
        <section data-test="due-today">
            <flux:heading class="mb-2">{{ __('Due today') }}</flux:heading>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($dueToday as $occurrence)
                    <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-bill', { id: {{ \Illuminate\Support\Js::from($occurrence->rule->id) }} })" data-test="due-today-row">
                        <x-ledger.row
                            :title="$occurrence->rule->name"
                            :subtitle="$occurrence->isOutflow() ? __('Not counted in today’s figure yet') : __('Expected in')"
                            :cents="$occurrence->amountCents()"
                            :symbol="$symbol"
                            icon="calendar"
                        />
                    </button>
                @endforeach
            </flux:card>
            <flux:text class="mt-2 text-xs">{{ __('Enter it as a transaction when it leaves the account.') }}</flux:text>
        </section>
    @endif

    <div class="grid gap-6 lg:grid-cols-5">
        <div class="flex flex-col gap-6 lg:col-span-3">
            @if ($logged !== [])
            <section data-test="logged-today">
                <div class="mb-2 flex items-baseline justify-between">
                    <flux:heading>{{ __('Logged today') }}</flux:heading>
                    <flux:text class="text-xs">{{ Format::plural(count($logged), 'entry', 'entries') }}</flux:text>
                </div>
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                    @foreach ($logged as $txn)
                        <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-entry', { id: @js($txn->id) })" wire:key="today-{{ $txn->id }}">
                            <x-ledger.row
                                :title="$txn->note !== '' ? $txn->note : $ledger->categoryName($txn->categoryId)"
                                :subtitle="$txn->transferId ? __('Transfer') : $ledger->categoryName($txn->categoryId).' · '.($ledger->account($txn->accountId)?->name ?? '')"
                                :cents="$txn->amountCents"
                                :symbol="$symbol"
                                :neutral="$txn->transferId !== null"
                                :hue="$ledger->category($txn->categoryId)?->hueIndex"
                                :icon="$txn->transferId ? 'arrows-right-left' : null"
                            />
                        </button>
                    @endforeach
                </flux:card>
            </section>
            @endif

            <section data-test="coming-up">
                <div class="flex items-baseline justify-between">
                    <flux:heading class="mb-2">{{ __('Coming up') }}</flux:heading>
                    <flux:link :href="route('ledger.bills')" wire:navigate class="text-sm">{{ __('All bills') }}</flux:link>
                </div>
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                    @forelse ($comingUp as $occurrence)
                        <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-bill', { id: {{ \Illuminate\Support\Js::from($occurrence->rule->id) }} })" data-test="coming-up-row">
                            <x-ledger.row
                                :title="$occurrence->rule->name"
                                :subtitle="Format::dayDate($occurrence->date).' · '.__('in :days', ['days' => Format::plural(\App\Tallora\Day::between($today, $occurrence->date), 'day')])"
                                :cents="$occurrence->amountCents()"
                                :symbol="$symbol"
                                icon="arrow-path"
                            />
                        </button>
                    @empty
                        <flux:text class="py-4">{{ __('No recurring bills yet. Add rent, a subscription or your salary and Kippan starts projecting ahead.') }}</flux:text>
                    @endforelse
                </flux:card>
            </section>
        </div>

        <section class="lg:col-span-2" data-test="accounts">
            <div class="flex items-baseline justify-between">
                <flux:heading class="mb-2">{{ __('Accounts') }}</flux:heading>
                <flux:link :href="route('ledger.accounts')" wire:navigate class="text-sm">{{ __('Manage') }}</flux:link>
            </div>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($accounts as $account)
                    <x-ledger.row
                        :title="$account->name"
                        :subtitle="Format::accountKind($account->kind)"
                        :cents="$ledger->balanceOf($account)"
                        :symbol="$symbol"
                        :signed="false"
                        neutral
                        :icon="match ($account->kind) { \App\Enums\AccountKind::Cash => 'banknotes', \App\Enums\AccountKind::Savings => 'building-library', \App\Enums\AccountKind::Card => 'credit-card', default => 'building-office' }"
                    />
                @endforeach
                <div class="flex items-center justify-between py-3 font-semibold">
                    <span class="text-sm">{{ __('Everything together') }}</span>
                    <span class="text-sm tabular-nums" data-test="total-balance">{{ Format::money($ledger->totalBalance(), $symbol) }}</span>
                </div>
            </flux:card>
        </section>
    </div>

    {{-- Keyed so a refresh of the page never redraws the open dialog. --}}
    <livewire:ledger.entry-form wire:key="entry-form" />
    <livewire:ledger.bill-detail />
    @if (is_string($openBill = request()->query('bill')) && $openBill !== '')
        {{-- Opened from a notification or email link. --}}
        <div x-data x-init="$nextTick(() => $dispatch('open-bill', { id: @js($openBill) }))"></div>
    @endif
</div>
