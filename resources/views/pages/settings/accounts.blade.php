<?php

use App\Actions\Tallora\DeleteAccount;
use App\Actions\Tallora\UpsertAccount;
use App\Enums\AccountKind;
use App\Livewire\LedgerComponent;
use App\Tallora\ClientId;
use App\Tallora\Format;
use App\Tallora\LedgerConflict;
use Flux\Flux;
use Livewire\Attributes\Title;

/**
 * The accounts money is kept in. Mirrors the app's accounts screen: an
 * account with history is archived, never deleted, so its entries keep
 * somewhere to belong.
 */
new #[Title('Accounts')] class extends LedgerComponent {
    public ?string $accountId = null;
    public string $name = '';
    public string $kind = 'checking';
    public string $opening = '0.00';
    public bool $archived = false;

    public function create(): void
    {
        $this->resetErrorBag();
        $this->reset('accountId', 'name', 'kind', 'opening', 'archived');

        Flux::modal('account')->show();
    }

    public function edit(string $id): void
    {
        $account = $this->ledger->account($id);

        if ($account === null) {
            return;
        }

        $this->resetErrorBag();
        $this->accountId = $account->id;
        $this->name = $account->name;
        $this->kind = $account->kind->value;
        $this->opening = Format::decimal($account->openingCents);
        $this->archived = $account->archived;

        Flux::modal('account')->show();
    }

    public function save(): void
    {
        $input = $this->validateFor([
            'name' => trim($this->name),
            'kind' => $this->kind,
            'openingCents' => Format::parseCents($this->opening, $this->symbol(), allowNegative: true),
            'archived' => $this->archived,
        ], UpsertAccount::rules(), ['openingCents' => 'opening'], [
            'openingCents.required' => __('Enter the balance, like 1200 or -450.00 for a card.'),
        ]);

        (new UpsertAccount)->handle($this->user(), $this->accountId ?? ClientId::next('acc'), $input);

        Flux::modal('account')->close();
        Flux::toast(variant: 'success', text: $this->accountId ? __('Account saved.') : __('Account added.'));
        $this->ledgerChanged();
    }

    public function delete(): void
    {
        if ($this->accountId === null) {
            return;
        }

        try {
            (new DeleteAccount)->handle($this->user(), $this->accountId);
        } catch (LedgerConflict $e) {
            $this->addError('archived', __('This account has entries or bills. Archive it instead.'));

            return;
        }

        Flux::modal('account')->close();
        Flux::toast(text: __('Account deleted.'));
        $this->ledgerChanged();
    }

    /**
     * Whether the open account has anything filed against it.
     */
    public function hasHistory(): bool
    {
        if ($this->accountId === null) {
            return false;
        }

        foreach ($this->ledger->data->txns as $t) {
            if ($t->accountId === $this->accountId) {
                return true;
            }
        }

        foreach ($this->ledger->data->bills as $b) {
            if ($b->accountId === $this->accountId) {
                return true;
            }
        }

        return false;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $live = $ledger->liveAccounts();
    $archivedAccounts = array_values(array_filter($ledger->accounts(), fn ($a) => $a->archived));
    $icon = fn ($kind) => match ($kind) { AccountKind::Cash => 'banknotes', AccountKind::Savings => 'building-library', AccountKind::Card => 'credit-card', default => 'building-office' };
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Accounts')" :subheading="__('Where your money is kept. Add the ones you spend from: your current account, the cards you use and cash.')" :wide="true">
        <div class="space-y-6">
            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @forelse ($live as $account)
                    <button type="button" class="block w-full text-left" wire:click="edit(@js($account->id))" wire:key="acc-{{ $account->id }}" data-test="account-row">
                        <x-ledger.row
                            :title="$account->name"
                            :subtitle="Format::accountKind($account->kind).' · '.__('opened with :amount', ['amount' => Format::money($account->openingCents, $symbol)])"
                            :cents="$ledger->balanceOf($account)"
                            :symbol="$symbol"
                            :signed="false"
                            neutral
                            :icon="$icon($account->kind)"
                        />
                    </button>
                @empty
                    <flux:text class="py-4">{{ __('No accounts yet. Add the one you spend from most.') }}</flux:text>
                @endforelse
                @if ($live !== [])
                    <div class="flex items-center justify-between py-3 text-sm font-semibold">
                        <span>{{ __('Everything together') }}</span>
                        <span class="tabular-nums">{{ Format::money($ledger->totalBalance(), $symbol) }}</span>
                    </div>
                @endif
            </flux:card>

            <flux:button icon="plus" wire:click="create" data-test="account-add">{{ __('Add account') }}</flux:button>

            @if ($archivedAccounts !== [])
                <div>
                    <flux:heading size="sm" class="mb-2">{{ __('Archived') }}</flux:heading>
                    <flux:card class="divide-y divide-zinc-100 py-0 opacity-75 dark:divide-zinc-700">
                        @foreach ($archivedAccounts as $account)
                            <button type="button" class="block w-full text-left" wire:click="edit(@js($account->id))" wire:key="acc-{{ $account->id }}">
                                <x-ledger.row :title="$account->name" :subtitle="Format::accountKind($account->kind)" :cents="$ledger->balanceOf($account)" :symbol="$symbol" :signed="false" neutral :icon="$icon($account->kind)" />
                            </button>
                        @endforeach
                    </flux:card>
                </div>
            @endif
        </div>

        <flux:modal name="account" class="w-full max-w-lg" data-test="account-modal">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $accountId ? __('Edit account') : __('New account') }}</flux:heading>

                <flux:input wire:model="name" :label="__('Name')" :placeholder="__('e.g. Everyday, Visa')" data-test="account-name" />

                <flux:radio.group wire:model="kind" :label="__('Kind')" variant="segmented">
                    @foreach (AccountKind::cases() as $case)
                        <flux:radio :value="$case->value" :label="Format::accountKind($case)" />
                    @endforeach
                </flux:radio.group>

                <flux:input wire:model="opening" :label="__('Balance it opened with').' ('.$symbol.')'" inputmode="decimal" :description="__('Its real balance on the day you start. For a card, what you owe as a negative number, e.g. -450.00.')" data-test="account-opening" />

                @if ($accountId)
                    <flux:switch wire:model="archived" :label="__('Archive')" :description="__('Keeps its entries but hides it from the entry form and today’s balances.')" data-test="account-archive" />
                    <flux:error name="archived" />
                @endif

                <div class="flex items-center gap-2">
                    @if ($accountId && ! $this->hasHistory())
                        <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this account?') }}" data-test="account-delete">{{ __('Delete') }}</flux:button>
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="account-save">{{ $accountId ? __('Save') : __('Add account') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::settings.layout>
</section>
