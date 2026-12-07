<?php

use App\Tallora\Format;
use App\Tallora\Ledger;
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
        unset($this->ledger);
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
        @php($broke = $safe->perDayCents() <= 0)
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
            <section data-test="logged-today">
                <div class="mb-2 flex items-baseline justify-between">
                    <flux:heading>{{ __('Logged today') }}</flux:heading>
                    <flux:text class="text-xs">{{ Format::plural(count($logged), 'entry', 'entries') }}</flux:text>
                </div>
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                    @forelse ($logged as $txn)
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
                    @empty
                        <flux:text class="py-4">{{ __('Nothing logged today. Press Add entry to put something in.') }}</flux:text>
                    @endforelse
                </flux:card>
            </section>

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

    <livewire:ledger.entry-form />
    <livewire:ledger.bill-detail />
</div>
