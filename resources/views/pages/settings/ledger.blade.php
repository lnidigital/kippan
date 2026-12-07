<?php

use App\Actions\Tallora\UpdateSettings;
use App\Livewire\LedgerComponent;
use App\Tallora\Format;
use Flux\Flux;
use Livewire\Attributes\Title;

/**
 * The two ledger settings kept on the user: when a budget period starts, and
 * the symbol printed before amounts. The app reads the same two values.
 */
new #[Title('Period & currency')] class extends LedgerComponent {
    /** The app's choices of symbol. */
    public const SYMBOLS = ['$', '£', '€', '¥', '₹', '₩', 'R$', 'kr'];

    public int $periodStartDay = 1;

    public string $currencySymbol = '$';

    public function mount(): void
    {
        $this->periodStartDay = $this->user()->organization()->period_start_day;
        $this->currencySymbol = $this->user()->organization()->currency_symbol;
    }

    public function save(): void
    {
        $input = $this->validateFor([
            'periodStartDay' => $this->periodStartDay,
            'currencySymbol' => trim($this->currencySymbol),
        ], UpdateSettings::rules());

        (new UpdateSettings)->handle($this->user(), $input);

        Flux::toast(variant: 'success', text: __('Settings saved.'));
        $this->ledgerChanged();
    }
}; ?>

@php
    $ledger = $this->ledger;
    $period = $ledger->period();
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Period & currency')" :subheading="__('When your budget resets, and the symbol shown before amounts.')">
        <form wire:submit="save" class="my-6 w-full space-y-8">
            <div class="space-y-2">
                <flux:select wire:model="periodStartDay" :label="__('Budget period starts on')" data-test="settings-period-day">
                    @for ($d = 1; $d <= 28; $d++)
                        <flux:select.option :value="$d">{{ __('day :d of the month', ['d' => $d]) }}</flux:select.option>
                    @endfor
                </flux:select>
                <flux:text class="text-sm">
                    {{ __('Most people are paid monthly but not on the 1st, and a budget that resets on the wrong day is wrong all month. It stops at 28: a period starting on the 30th has no valid start in February.') }}
                </flux:text>
                <flux:text class="text-sm">
                    {{ __('The current period runs :start to :end.', ['start' => Format::fullDate($period->start), 'end' => Format::fullDate($period->end)]) }}
                </flux:text>
            </div>

            <div class="space-y-2">
                <flux:radio.group wire:model="currencySymbol" :label="__('Currency symbol')" variant="segmented" data-test="settings-symbol">
                    @foreach ($this::SYMBOLS as $symbol)
                        <flux:radio :value="$symbol" :label="$symbol" />
                    @endforeach
                </flux:radio.group>
                <flux:text class="text-sm">{{ __('A symbol, not a currency. Nothing is converted: Kippan holds no exchange rates and does one currency at a time.') }}</flux:text>
                <flux:error name="currencySymbol" />
            </div>

            <flux:button variant="primary" type="submit" data-test="settings-save">{{ __('Save') }}</flux:button>
        </form>
    </x-pages::settings.layout>
</section>
