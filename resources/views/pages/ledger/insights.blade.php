<?php

use App\Livewire\LedgerComponent;
use App\Tallora\BudgetPeriod;
use App\Tallora\Format;
use App\Tallora\LadderChart;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;

/**
 * The web's Insights: the projected balance as a staircase, and where a
 * period's money went as a treemap. Mirrors the app's Insights tab; both
 * charts are drawn on the server from the shared engine.
 */
new #[Title('Insights')] class extends LedgerComponent {
    /** How many periods back the treemap shows. */
    public const MAX_BACK = 24;

    /** How far the projection looks: 30 or 60 days. */
    #[Url(except: 30)]
    public int $horizon = 30;

    /** 0 is the current period. */
    #[Url(as: 'back', except: 0)]
    public int $periodsBack = 0;

    /** The treemap block whose entries are listed, or null. '' is Uncategorized. */
    public ?string $categoryId = null;

    public function setHorizon(int $days): void
    {
        $this->horizon = in_array($days, [30, 60], true) ? $days : 30;
    }

    public function step(int $delta): void
    {
        $this->periodsBack = max(0, min(self::MAX_BACK, $this->periodsBack - $delta));
        $this->categoryId = null;
    }

    public function pick(string $categoryId): void
    {
        $this->categoryId = $this->categoryId === $categoryId ? null : $categoryId;
    }

    public function shownPeriod(): BudgetPeriod
    {
        $period = $this->ledger->period();

        for ($i = 0; $i < max(0, min(self::MAX_BACK, $this->periodsBack)); $i++) {
            $period = $period->previous();
        }

        return $period;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $hasBills = $ledger->bills() !== [];
    $series = $ledger->ladder($horizon);
    $chart = new LadderChart($series);
    $low = $series->low();
    [$scaleMin, $scaleMax] = $chart->range();
    $unset = collect($ledger->accounts())->every(fn ($a) => $a->openingCents === 0);

    $period = $this->shownPeriod();
    $spend = $ledger->spendByCategory($period);
    // Laid out at a fixed size and placed by percentage, so the blocks keep the shape the engine gave them.
    [$tw, $th] = [1000, 420];
    $cells = $ledger->engine()->squarify($spend, $tw, $th);
    $spent = $ledger->spentIn($period);
    $earned = $ledger->earnedIn($period);
    $picked = $categoryId === null ? [] : array_values(array_filter(
        $ledger->txnsIn($period),
        fn ($t) => $t->kind === \App\Enums\TransactionKind::Expense && ($t->categoryId ?? '') === $categoryId,
    ));
@endphp

<div class="mx-auto flex w-full max-w-5xl flex-col gap-8">
    <flux:heading size="xl" level="1">{{ __('Insights') }}</flux:heading>

    {{-- The projection --}}
    <section data-test="ladder">
        <div class="mb-3 flex items-center justify-between">
            <flux:heading size="lg">{{ __('Balance ahead') }}</flux:heading>
            <flux:radio.group wire:model.live="horizon" variant="segmented" size="sm" data-test="ladder-horizon">
                <flux:radio :value="30" label="30 d" />
                <flux:radio :value="60" label="60 d" />
            </flux:radio.group>
        </div>

        <flux:card class="space-y-3">
            @unless ($hasBills)
                <flux:text>{{ __('No recurring bills yet, so there is nothing to project. Add rent, a subscription or your salary and this becomes a staircase.') }}</flux:text>
                <flux:button size="sm" :href="route('ledger.bills')" wire:navigate>{{ __('Add a recurring bill') }}</flux:button>
            @else
                @if ($low)
                    <div class="flex items-center gap-2 text-sm" data-test="ladder-low">
                        <flux:icon.arrow-trending-down variant="micro" class="text-[#9B2C1E] dark:text-[#F0A093]" />
                        <span>{{ __('Lowest point') }}</span>
                        <span class="font-semibold">{{ Format::dayDate($low->date) }}</span>
                        <span>·</span>
                        <span @class(['font-bold tabular-nums', 'text-[#9B2C1E] dark:text-[#F0A093]' => $series->goesNegative()])>{{ Format::money($low->balanceCents, $symbol) }}</span>
                    </div>
                @endif

                <svg viewBox="0 0 {{ $chart->width }} {{ $chart->height }}" class="h-auto w-full text-zinc-800 dark:text-zinc-100" role="img" aria-label="{{ __('Projected balance over the next :days days', ['days' => $horizon]) }}" data-test="ladder-chart">
                    {{-- Scale --}}
                    <line x1="{{ LadderChart::LEFT }}" x2="{{ $chart->width - 4 }}" y1="{{ $chart->y($scaleMax) }}" y2="{{ $chart->y($scaleMax) }}" class="stroke-zinc-200 dark:stroke-zinc-700" stroke-dasharray="3 4" />
                    <line x1="{{ LadderChart::LEFT }}" x2="{{ $chart->width - 4 }}" y1="{{ $chart->zeroY() }}" y2="{{ $chart->zeroY() }}" class="stroke-zinc-300 dark:stroke-zinc-600" />
                    <text x="{{ LadderChart::LEFT - 6 }}" y="{{ $chart->y($scaleMax) + 4 }}" text-anchor="end" class="fill-zinc-500 text-[11px]">{{ Format::compact($scaleMax, $symbol) }}</text>
                    <text x="{{ LadderChart::LEFT - 6 }}" y="{{ $chart->zeroY() + 4 }}" text-anchor="end" class="fill-zinc-500 text-[11px]">{{ Format::compact(0, $symbol) }}</text>
                    @if ($scaleMin < 0)
                        <text x="{{ LadderChart::LEFT - 6 }}" y="{{ $chart->y($scaleMin) + 4 }}" text-anchor="end" class="fill-[#9B2C1E] text-[11px]">{{ Format::compact($scaleMin, $symbol) }}</text>
                    @endif

                    {{-- The staircase --}}
                    <path d="{{ $chart->area() }}" class="fill-[#2B3A8F]/10 dark:fill-[#93A2E8]/15" />
                    <path d="{{ $chart->line() }}" fill="none" class="stroke-[#2B3A8F] dark:stroke-[#93A2E8]" stroke-width="2" stroke-linejoin="round" />

                    {{-- A tick under each day something lands --}}
                    @foreach ($chart->eventDays() as $i)
                        <line x1="{{ $chart->x($i) }}" x2="{{ $chart->x($i) }}" y1="{{ $chart->height - LadderChart::BOTTOM }}" y2="{{ $chart->height - LadderChart::BOTTOM + 4 }}" class="stroke-zinc-400" />
                    @endforeach

                    @if ($low)
                        <circle cx="{{ $chart->x($series->lowIndex) }}" cy="{{ $chart->y($low->balanceCents) }}" r="4.5" @class(['fill-[#9B2C1E]' => $series->goesNegative(), 'fill-[#2B3A8F] dark:fill-[#93A2E8]' => ! $series->goesNegative()]) />
                    @endif

                    <text x="{{ LadderChart::LEFT }}" y="{{ $chart->height - 4 }}" class="fill-zinc-500 text-[11px]">{{ __('Today') }}</text>
                    <text x="{{ $chart->width - 4 }}" y="{{ $chart->height - 4 }}" text-anchor="end" class="fill-zinc-500 text-[11px]">{{ Format::shortDate($series->points[count($series->points) - 1]->date) }}</text>
                </svg>

                <flux:text class="text-xs">{{ __('Each step is a bill or a payday, on the day it lands. Nothing here is written to the ledger: it is what your rules say is coming.') }}</flux:text>
                @if ($unset)
                    <flux:text class="text-xs">
                        {{ __('Your accounts have no starting balance, so this line begins at zero.') }}
                        <flux:link :href="route('ledger.accounts')" wire:navigate>{{ __('Set one on Accounts') }}</flux:link>
                        {{ __('and it becomes a real projection.') }}
                    </flux:text>
                @endif
            @endunless
        </flux:card>
    </section>

    {{-- Where the money went --}}
    <section data-test="treemap">
        <div class="mb-3 flex items-center justify-between">
            <div class="flex items-center gap-2">
                <flux:button size="sm" variant="ghost" icon="chevron-left" wire:click="step(-1)" :disabled="$periodsBack >= $this::MAX_BACK" :tooltip="__('Earlier')" data-test="treemap-prev" />
                <div class="min-w-40 text-center">
                    <flux:heading size="lg">{{ Format::monthYear($period->labelMonth()) }}</flux:heading>
                    <flux:text class="text-xs">{{ Format::shortDate($period->start) }} – {{ Format::shortDate($period->end) }}</flux:text>
                </div>
                <flux:button size="sm" variant="ghost" icon="chevron-right" wire:click="step(1)" :disabled="$periodsBack === 0" :tooltip="__('Later')" data-test="treemap-next" />
            </div>
            <div class="flex gap-6 text-right text-sm">
                <div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Spent') }}</div>
                    <div class="font-semibold tabular-nums text-[#B0483B] dark:text-[#E08A7C]" data-test="treemap-spent">{{ Format::money($spent, $symbol) }}</div>
                </div>
                <div>
                    <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Received') }}</div>
                    <div class="font-semibold tabular-nums text-[#2E8C7A] dark:text-[#6FC7B2]">{{ Format::money($earned, $symbol) }}</div>
                </div>
            </div>
        </div>

        @if ($cells === [])
            <flux:card><flux:text>{{ __('Nothing was spent in this period.') }}</flux:text></flux:card>
        @else
            <div class="relative w-full overflow-hidden rounded-xl" style="aspect-ratio: {{ $tw }} / {{ $th }}">
                @foreach ($cells as $cell)
                    @php
                        $category = $ledger->category($cell->id === '' ? null : $cell->id);
                        $share = $spent > 0 ? round($cell->value / max(1, array_sum(array_column($spend, 'value'))) * 100) : 0;
                    @endphp
                    <button type="button" wire:click="pick({{ \Illuminate\Support\Js::from($cell->id) }})" wire:key="cell-{{ $cell->id }}"
                        @class(['absolute overflow-hidden border-2 border-white p-2 text-left text-white transition dark:border-zinc-800', 'opacity-60' => $categoryId !== null && $categoryId !== $cell->id])
                        style="left: {{ $cell->left / $tw * 100 }}%; top: {{ $cell->top / $th * 100 }}%; width: {{ $cell->width / $tw * 100 }}%; height: {{ $cell->height / $th * 100 }}%; background: {{ Format::hue($category?->hueIndex) }}"
                        title="{{ ($category?->name ?? __('Uncategorized')).' · '.Format::money((int) $cell->value, $symbol) }}" data-test="treemap-cell">
                        @if ($cell->width > 70 && $cell->height > 40)
                            <div class="truncate text-sm font-semibold">{{ $category?->name ?? __('Uncategorized') }}</div>
                            <div class="truncate text-xs tabular-nums opacity-90">{{ Format::money((int) $cell->value, $symbol) }} · {{ $share }}%</div>
                        @endif
                    </button>
                @endforeach
            </div>
            <flux:text class="mt-2 text-xs">{{ __('Area is what it cost. Click a block for the entries behind it.') }}</flux:text>
        @endif

        @if ($categoryId !== null)
            <div class="mt-4" data-test="treemap-entries">
                <div class="mb-2 flex items-baseline justify-between">
                    <flux:heading>{{ $ledger->category($categoryId === '' ? null : $categoryId)?->name ?? __('Uncategorized') }}</flux:heading>
                    <flux:text class="text-xs">{{ __(':entries in :month', ['entries' => Format::plural(count($picked), 'entry', 'entries'), 'month' => Format::monthYear($period->labelMonth())]) }}</flux:text>
                </div>
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                    @foreach ($picked as $txn)
                        <button type="button" class="block w-full text-left" x-on:click="$dispatch('open-entry', { id: @js($txn->id) })" wire:key="picked-{{ $txn->id }}">
                            <x-ledger.row
                                :title="$txn->note !== '' ? $txn->note : $ledger->categoryName($txn->categoryId)"
                                :subtitle="Format::dayDate($txn->date).' · '.($ledger->account($txn->accountId)?->name ?? '')"
                                :cents="$txn->amountCents"
                                :symbol="$symbol"
                                :hue="$ledger->category($txn->categoryId)?->hueIndex"
                            />
                        </button>
                    @endforeach
                </flux:card>
            </div>
        @endif
    </section>

    {{-- Keyed so a refresh of the page never redraws the open dialog. --}}
    <livewire:ledger.entry-form wire:key="entry-form" />
</div>
