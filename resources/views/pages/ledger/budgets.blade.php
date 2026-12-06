<?php

use App\Actions\Tallora\DeleteEnvelope;
use App\Actions\Tallora\UpsertEnvelope;
use App\Livewire\LedgerComponent;
use App\Tallora\ClientId;
use App\Tallora\Format;
use Flux\Flux;
use Livewire\Attributes\Title;

/**
 * The web's Budgets: one envelope per spending category, each an allowance
 * for the budget period. Mirrors the app's budgets and envelope screens.
 */
new #[Title('Budgets')] class extends LedgerComponent {
    /** The envelope open in the dialog. */
    public ?string $envelopeId = null;

    /** The category a new envelope is being made for. */
    public ?string $newCategoryId = null;

    public string $allowance = '';

    public bool $rollover = false;

    public function openEnvelope(string $id): void
    {
        $envelope = collect($this->ledger->envelopes())->firstWhere('id', $id);

        if ($envelope === null) {
            return;
        }

        $this->resetErrorBag();
        $this->envelopeId = $envelope->id;
        $this->newCategoryId = null;
        $this->allowance = Format::decimal($envelope->budgetCents);
        $this->rollover = $envelope->rollover;

        Flux::modal('envelope')->show();
    }

    public function newEnvelope(string $categoryId): void
    {
        $this->resetErrorBag();
        $this->envelopeId = null;
        $this->newCategoryId = $categoryId;
        $this->allowance = '';
        $this->rollover = false;

        Flux::modal('envelope')->show();
    }

    public function save(): void
    {
        $user = $this->user();
        $existing = $this->envelopeId === null ? null : collect($this->ledger->envelopes())->firstWhere('id', $this->envelopeId);
        $cents = Format::parseCents($this->allowance, $this->symbol());

        $input = $this->validateFor([
            'categoryId' => $existing?->categoryId ?? $this->newCategoryId,
            'budgetCents' => $cents,
            'rollover' => $this->rollover,
        ], UpsertEnvelope::rules($user), ['budgetCents' => 'allowance'], [
            'budgetCents.required' => __('Enter an allowance, like 200 or 45.50.'),
        ]);

        try {
            (new UpsertEnvelope)->handle($user, $this->envelopeId ?? ClientId::next('env'), $input);
        } catch (\Illuminate\Validation\ValidationException $e) {
            throw $this->onFields($e, ['categoryId' => 'allowance']);
        }

        Flux::modal('envelope')->close();
        Flux::toast(variant: 'success', text: $existing ? __('Envelope saved.') : __('Envelope added.'));
        $this->ledgerChanged();
    }

    public function remove(): void
    {
        if ($this->envelopeId === null) {
            return;
        }

        (new DeleteEnvelope)->handle($this->user(), $this->envelopeId);

        Flux::modal('envelope')->close();
        Flux::toast(text: __('Envelope removed. Spending in that category still shows in Activity.'));
        $this->ledgerChanged();
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $period = $ledger->period();
    $states = $ledger->envelopeStates();
    $taken = array_map(fn ($e) => $e->categoryId, $ledger->envelopes());
    $unbudgeted = array_values(array_filter($ledger->categories(), fn ($c) => ! $c->isIncome && ! in_array($c->id, $taken, true)));
    $available = array_sum(array_map(fn ($s) => $s->availableCents(), $states));
    $spent = array_sum(array_map(fn ($s) => $s->spentCents, $states));
    $open = $envelopeId === null ? null : collect($states)->firstWhere(fn ($s) => $s->envelope->id === $envelopeId);
    $openCategoryId = $open?->envelope->categoryId ?? $newCategoryId;
@endphp

<div class="mx-auto flex w-full max-w-5xl flex-col gap-6">
    <div class="flex items-end justify-between gap-4">
        <div>
            <flux:heading size="xl" level="1">{{ __('Budgets') }}</flux:heading>
            <flux:text class="mt-1">{{ Format::shortDate($period->start) }} – {{ Format::shortDate($period->end) }} · {{ Format::plural($period->daysRemainingFrom($ledger->today), 'day') }} {{ __('left') }}</flux:text>
        </div>

        @if ($states !== [])
            <div class="text-right">
                <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Left in the envelopes') }}</div>
                <div @class(['text-2xl font-bold tabular-nums', 'text-[#9B2C1E] dark:text-[#F0A093]' => $available - $spent < 0]) data-test="budgets-left">
                    {{ Format::money($available - $spent, $symbol) }}
                </div>
                <div class="text-xs text-zinc-500 tabular-nums dark:text-zinc-400">
                    {{ __(':spent spent of :total', ['spent' => Format::money($spent, $symbol), 'total' => Format::money($available, $symbol)]) }}
                </div>
            </div>
        @endif
    </div>

    @if ($states === [])
        <flux:card class="space-y-2" data-test="no-envelopes">
            <flux:heading size="lg">{{ __('No envelopes yet') }}</flux:heading>
            <flux:text>{{ __('An envelope is one category’s allowance for the period. Pick a category below and give it an amount; Today then works out what is safe to spend each day.') }}</flux:text>
        </flux:card>
    @else
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($states as $state)
                @php
                    $category = $ledger->category($state->envelope->categoryId);
                    $over = $state->isOverspent();
                @endphp
                <button type="button" wire:click="openEnvelope(@js($state->envelope->id))" wire:key="env-{{ $state->envelope->id }}" class="text-left" data-test="envelope">
                    <flux:card class="h-full space-y-3 transition hover:border-zinc-400 dark:hover:border-zinc-500">
                        <div class="flex items-center gap-2">
                            <span class="size-2.5 rounded-full" style="background: {{ Format::hue($category?->hueIndex) }}"></span>
                            <span class="flex-1 truncate font-medium">{{ $category?->name ?? __('Uncategorized') }}</span>
                            @if ($state->envelope->rollover)
                                <flux:badge size="sm">{{ __('Rolls over') }}</flux:badge>
                            @endif
                        </div>

                        <div>
                            <div @class(['text-2xl font-bold tabular-nums', 'text-[#9B2C1E] dark:text-[#F0A093]' => $over])>
                                {{ $over ? __('Over by :amount', ['amount' => Format::money(-$state->remainingCents(), $symbol)]) : Format::money($state->remainingCents(), $symbol) }}
                            </div>
                            <div class="text-xs text-zinc-500 tabular-nums dark:text-zinc-400">
                                {{ __(':spent of :available', ['spent' => Format::money($state->spentCents, $symbol), 'available' => Format::money($state->availableCents(), $symbol)]) }}
                                @if ($state->carriedCents !== 0)
                                    · {{ __(':carried carried in', ['carried' => Format::money($state->carriedCents, $symbol, true)]) }}
                                @endif
                            </div>
                        </div>

                        {{-- How much of the envelope is spent; full and red once it is overspent. --}}
                        <div class="h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700">
                            <div class="h-full rounded-full" style="width: {{ round(min(1, max(0, $state->fill())) * 100) }}%; background: {{ $over ? '#B0483B' : Format::hue($category?->hueIndex) }}"></div>
                        </div>
                    </flux:card>
                </button>
            @endforeach
        </div>
    @endif

    @if ($unbudgeted !== [])
        <section data-test="unbudgeted">
            <flux:heading class="mb-1">{{ __('No budget yet') }}</flux:heading>
            <flux:text class="mb-3 text-sm">{{ __('Spending in these still shows in Activity, but it is not counted in what is safe to spend.') }}</flux:text>
            <div class="flex flex-wrap gap-2">
                @foreach ($unbudgeted as $category)
                    <flux:button size="sm" icon="plus" wire:click="newEnvelope({{ \Illuminate\Support\Js::from($category->id) }})" wire:key="unbudgeted-{{ $category->id }}" data-test="add-envelope">
                        <span class="me-1 inline-block size-2 rounded-full" style="background: {{ Format::hue($category->hueIndex) }}"></span>
                        {{ $category->name }}
                    </flux:button>
                @endforeach
            </div>
        </section>
    @elseif ($ledger->categories() === [])
        <flux:text>
            {{ __('There are no spending categories yet.') }}
            <flux:link :href="route('ledger.categories')" wire:navigate>{{ __('Add categories') }}</flux:link>
        </flux:text>
    @endif

    <flux:modal name="envelope" class="w-full max-w-lg" data-test="envelope-modal">
        <form wire:submit="save" class="space-y-5">
            <div class="flex items-center gap-2">
                <span class="size-3 rounded-full" style="background: {{ Format::hue($ledger->category($openCategoryId)?->hueIndex) }}"></span>
                <flux:heading size="lg">{{ $ledger->categoryName($openCategoryId) }}</flux:heading>
            </div>

            @if ($open)
                <div class="grid grid-cols-3 gap-3 text-sm">
                    <div>
                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Allowance') }}</div>
                        <div class="font-semibold tabular-nums">{{ Format::money($open->budgetCents, $symbol) }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ __('Carried in') }}</div>
                        <div class="font-semibold tabular-nums">{{ Format::money($open->carriedCents, $symbol, true) }}</div>
                    </div>
                    <div>
                        <div class="text-xs text-zinc-500 dark:text-zinc-400">{{ $open->isOverspent() ? __('Over by') : __('Left') }}</div>
                        <div @class(['font-semibold tabular-nums', 'text-[#9B2C1E] dark:text-[#F0A093]' => $open->isOverspent()])>{{ Format::money(abs($open->remainingCents()), $symbol) }}</div>
                    </div>
                </div>
            @endif

            <flux:input wire:model="allowance" :label="__('Allowance per period').' ('.$symbol.')'" inputmode="decimal" placeholder="0.00" data-test="envelope-allowance" />

            <flux:switch wire:model="rollover" :label="__('Carry the remainder forward')" :description="__('What is left at the end of the period is added to the next one, and an overspend is taken from it.')" data-test="envelope-rollover" />

            @if ($open)
                @php($entries = $ledger->txnsIn($period, $open->envelope->categoryId))
                <div>
                    <flux:heading size="sm" class="mb-1">{{ __('Entries this period') }}</flux:heading>
                    <div class="max-h-56 divide-y divide-zinc-100 overflow-y-auto dark:divide-zinc-700">
                        @forelse ($entries as $txn)
                            <x-ledger.row
                                :title="$txn->note !== '' ? $txn->note : $ledger->categoryName($txn->categoryId)"
                                :subtitle="Format::dayDate($txn->date).' · '.($ledger->account($txn->accountId)?->name ?? '')"
                                :cents="$txn->amountCents"
                                :symbol="$symbol"
                                :hue="$ledger->category($txn->categoryId)?->hueIndex"
                                class="py-2"
                            />
                        @empty
                            <flux:text class="py-2 text-sm">{{ __('Nothing yet this period.') }}</flux:text>
                        @endforelse
                    </div>
                </div>
            @endif

            <div class="flex items-center gap-2">
                @if ($open)
                    <flux:button variant="ghost" icon="trash" wire:click="remove" wire:confirm="{{ __('Remove this envelope? Its entries stay in Activity.') }}" data-test="envelope-remove">
                        {{ __('Remove') }}
                    </flux:button>
                @endif
                <flux:spacer />
                <flux:modal.close>
                    <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                </flux:modal.close>
                <flux:button type="submit" variant="primary" data-test="envelope-save">{{ $open ? __('Save') : __('Add envelope') }}</flux:button>
            </div>
        </form>
    </flux:modal>
</div>
