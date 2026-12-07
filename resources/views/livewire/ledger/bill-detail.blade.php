<?php

use App\Tallora\Data\BillRule;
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

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger(Auth::user());
    }

    #[On('open-bill')]
    public function open(string $id): void
    {
        unset($this->ledger);
        $this->ruleId = $id;

        if ($this->rule() !== null) {
            Flux::modal('bill')->show();
        }
    }

    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger);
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

                <div class="flex items-center gap-2">
                    <flux:text class="text-xs">{{ __('Matched by name, account and date, so an entry can be missed or included by mistake.') }}</flux:text>
                    <flux:spacer />
                    <flux:button :href="route('ledger.bills')" wire:navigate size="sm" data-test="bill-manage">{{ __('Edit on Recurring') }}</flux:button>
                </div>
            </div>
        @endif
    </flux:modal>
</div>
