<?php

use App\Enums\TransactionKind;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Ledger;
use App\Tallora\Today;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The web's Activity: every entry, filtered and grouped by day, newest first.
 * Mirrors the app's activity_controller.dart.
 */
new #[Title('Activity')] class extends Component {
    /** How many entries a page shows before "Show more". */
    private const PAGE = 100;

    #[Url(as: 'q', except: '')]
    public string $query = '';

    /** all, out, in or transfers. */
    #[Url(except: 'all')]
    public string $filter = 'all';

    #[Url(as: 'account', except: '')]
    public string $accountId = '';

    #[Url(as: 'category', except: '')]
    public string $categoryId = '';

    public int $limit = self::PAGE;

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger(Auth::user());
    }

    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger);
    }

    public function updated(string $property): void
    {
        if (in_array($property, ['query', 'filter', 'accountId', 'categoryId'], true)) {
            $this->limit = self::PAGE;
        }
    }

    public function clearNarrowing(): void
    {
        $this->reset('query', 'filter', 'accountId', 'categoryId', 'limit');
    }

    public function showMore(): void
    {
        $this->limit += self::PAGE;
    }

    public function hasNarrowing(): bool
    {
        return $this->query !== '' || $this->filter !== 'all' || $this->accountId !== '' || $this->categoryId !== '';
    }

    /**
     * @return list<Txn>
     */
    #[Computed]
    public function matching(): array
    {
        $ledger = $this->ledger;
        $q = mb_strtolower(trim($this->query));

        return array_values(array_filter($ledger->txns(), function (Txn $t) use ($ledger, $q) {
            $kindMatches = match ($this->filter) {
                'out' => $t->kind === TransactionKind::Expense,
                'in' => $t->kind === TransactionKind::Income,
                'transfers' => $t->kind === TransactionKind::Transfer,
                default => true,
            };

            if (! $kindMatches
                || ($this->accountId !== '' && $t->accountId !== $this->accountId)
                || ($this->categoryId !== '' && $t->categoryId !== $this->categoryId)) {
                return false;
            }

            // What a person would type: the note, the category and the account.
            return $q === ''
                || str_contains(mb_strtolower($t->note), $q)
                || str_contains(mb_strtolower($ledger->categoryName($t->categoryId)), $q)
                || str_contains(mb_strtolower($ledger->account($t->accountId)?->name ?? ''), $q);
        }));
    }

    /**
     * The shown entries grouped by day. A day's net leaves transfers out: a
     * transfer nets to zero across the two accounts.
     *
     * @return list<array{date: \DateTimeImmutable, entries: list<Txn>, net: int}>
     */
    public function days(): array
    {
        $days = [];

        foreach (array_slice($this->matching, 0, $this->limit) as $t) {
            $key = Day::encode($t->date);
            $days[$key] ??= ['date' => $t->date, 'entries' => [], 'net' => 0];
            $days[$key]['entries'][] = $t;

            if ($t->transferId === null) {
                $days[$key]['net'] += $t->amountCents;
            }
        }

        return array_values($days);
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = auth()->user()->currency_symbol;
    $total = count($this->matching);
    $days = $this->days();
@endphp

<div class="mx-auto flex w-full max-w-4xl flex-col gap-6">
    <div class="flex items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Activity') }}</flux:heading>
            <flux:text class="mt-1" data-test="match-count">{{ Format::plural($total, 'entry', 'entries') }}</flux:text>
        </div>

        <flux:button variant="primary" icon="plus" x-on:click="$dispatch('open-entry')" data-test="add-entry">
            {{ __('Add entry') }}
        </flux:button>
    </div>

    <div class="flex flex-wrap items-end gap-3">
        <flux:radio.group wire:model.live="filter" variant="segmented" data-test="activity-filter">
            <flux:radio value="all" :label="__('All')" />
            <flux:radio value="out" :label="__('Out')" />
            <flux:radio value="in" :label="__('In')" />
            <flux:radio value="transfers" :label="__('Transfers')" />
        </flux:radio.group>

        <div class="w-44">
            <flux:select wire:model.live="accountId" size="sm" data-test="activity-account">
                <flux:select.option value="">{{ __('Every account') }}</flux:select.option>
                @foreach ($ledger->accounts() as $account)
                    <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <div class="w-44">
            <flux:select wire:model.live="categoryId" size="sm" data-test="activity-category">
                <flux:select.option value="">{{ __('Every category') }}</flux:select.option>
                @foreach ($ledger->categories() as $category)
                    <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                @endforeach
            </flux:select>
        </div>

        <div class="min-w-48 flex-1">
            <flux:input wire:model.live.debounce.300ms="query" size="sm" icon="magnifying-glass" :placeholder="__('Search notes, categories, accounts')" clearable data-test="activity-search" />
        </div>

        @if ($this->hasNarrowing())
            <flux:button size="sm" variant="ghost" wire:click="clearNarrowing" data-test="activity-clear">{{ __('Clear') }}</flux:button>
        @endif
    </div>

    @forelse ($days as $day)
        <section wire:key="day-{{ Day::encode($day['date']) }}">
            <div class="mb-1 flex items-baseline justify-between px-1">
                <flux:heading size="sm">
                    {{ Format::relativeDay($day['date'], $ledger->today) }}
                    <span class="ms-1 font-normal text-zinc-500 dark:text-zinc-400">{{ Format::fullDate($day['date']) }}</span>
                </flux:heading>
                @if ($day['net'] !== 0)
                    <span class="text-xs tabular-nums text-zinc-500 dark:text-zinc-400">{{ Format::money($day['net'], $symbol, true) }}</span>
                @endif
            </div>
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @foreach ($day['entries'] as $txn)
                    <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-entry', { id: @js($txn->id) })" wire:key="txn-{{ $txn->id }}" data-test="activity-row">
                        <x-ledger.row
                            :title="$txn->note !== '' ? $txn->note : ($txn->transferId ? __('Transfer') : $ledger->categoryName($txn->categoryId))"
                            :subtitle="($txn->transferId ? __('Transfer') : $ledger->categoryName($txn->categoryId)).' · '.($ledger->account($txn->accountId)?->name ?? '')"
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
    @empty
        <flux:card data-test="activity-empty">
            <flux:text>
                {{ $this->hasNarrowing() ? __('Nothing matches. Try clearing the filters.') : __('Nothing entered yet. Press Add entry to put something in.') }}
            </flux:text>
        </flux:card>
    @endforelse

    @if ($total > $this->limit)
        <div class="flex justify-center">
            <flux:button wire:click="showMore" data-test="activity-more">
                {{ __('Show more (:count left)', ['count' => $total - $this->limit]) }}
            </flux:button>
        </div>
    @endif

    <livewire:ledger.entry-form />
</div>
