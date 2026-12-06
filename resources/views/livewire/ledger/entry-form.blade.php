<?php

use App\Actions\Tallora\DeleteTransaction;
use App\Actions\Tallora\DeleteTransfer;
use App\Actions\Tallora\SaveTransfer;
use App\Actions\Tallora\UpsertBillRule;
use App\Enums\Cadence;
use App\Actions\Tallora\UpsertTransaction;
use App\Enums\TransactionKind;
use App\Models\User;
use App\Tallora\ClientId;
use App\Tallora\Data\Txn;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Ledger;
use App\Tallora\LedgerRules;
use App\Tallora\Today;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * Adding or changing an entry: the app's keypad screen as a dialog.
 *
 * Opened with the `open-entry` browser event, with an `id` to open an existing
 * entry. Saves through the same actions as the API, then announces
 * `ledger-changed` so the page under it works its figures out again.
 *
 * Like the app, a transfer is entered as a pair and is not edited afterwards:
 * it can only be deleted, which removes both halves.
 */
new class extends Component {
    /** The app id of the entry being changed, or null for a new one. */
    public ?string $editingId = null;

    /** The transfer being shown, when the entry opened is half of one. */
    public ?string $transferId = null;

    public string $kind = 'expense';
    public string $amount = '';
    public string $date = '';
    public ?string $accountId = null;
    public ?string $toAccountId = null;
    public ?string $categoryId = null;
    public string $note = '';

    /** Also save a recurring rule, so Kippan expects this again. */
    public bool $repeats = false;

    /** weekly, monthly or yearly. */
    public string $cadence = 'monthly';

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger($this->user());
    }

    #[On('open-entry')]
    public function open(?string $id = null): void
    {
        unset($this->ledger);
        $this->resetErrorBag();
        $this->reset('editingId', 'transferId', 'amount', 'note', 'toAccountId', 'repeats', 'cadence');

        $ledger = $this->ledger;
        $existing = $id === null ? null : $this->find($id);

        if ($existing !== null) {
            $this->editingId = $existing->id;
            $this->transferId = $existing->transferId;
            $this->kind = $existing->kind->value;
            $this->amount = $this->decimal(abs($existing->amountCents));
            $this->date = Day::encode($existing->date);
            $this->accountId = $existing->accountId;
            $this->categoryId = $existing->categoryId;
            $this->note = $existing->note;

            if ($existing->transferId !== null) {
                // Show the pair the way it was entered: from the outgoing half to the incoming one.
                foreach ($ledger->txns() as $t) {
                    if ($t->transferId !== $existing->transferId) {
                        continue;
                    }

                    if ($t->amountCents < 0) {
                        $this->accountId = $t->accountId;
                    } else {
                        $this->toAccountId = $t->accountId;
                    }
                }
            }
        } else {
            $this->kind = 'expense';
            $this->date = Day::encode($ledger->today);
            $this->accountId = $this->recentAccount();
            $this->categoryId = $this->recentSpendCategory();
            $this->toAccountId = $this->otherAccount();
        }

        Flux::modal('entry')->show();
    }

    public function updatedKind(string $value): void
    {
        // A category from the other side of the ledger would be silently wrong.
        if ($value === 'transfer') {
            $this->toAccountId ??= $this->otherAccount();

            return;
        }

        $ids = array_map(fn ($c) => $c->id, $this->pickableCategories());

        if (! in_array($this->categoryId, $ids, true)) {
            $this->categoryId = $ids[0] ?? null;
        }
    }

    public function save(): void
    {
        if ($this->transferId !== null) {
            return;
        }

        $user = $this->user();
        $cents = $this->cents();

        if ($cents === null) {
            throw ValidationException::withMessages(['amount' => __('Enter an amount, like 12.50.')]);
        }

        $note = trim($this->note);

        try {
            if ($this->kind === 'transfer') {
                $input = Validator::make([
                    'date' => $this->date,
                    'fromAccountId' => $this->accountId,
                    'toAccountId' => $this->toAccountId,
                    'amountCents' => $cents,
                    'note' => $note,
                    'fromTransactionId' => ClientId::next('txn'),
                    'toTransactionId' => ClientId::next('txn'),
                ], SaveTransfer::rules($user), [
                    'toAccountId.different' => __('Pick two different accounts.'),
                ])->validate();

                (new SaveTransfer)->handle($user, ClientId::next('xfer'), $input);
            } else {
                $input = Validator::make([
                    'date' => $this->date,
                    'accountId' => $this->accountId,
                    'amountCents' => $this->kind === 'income' ? $cents : -$cents,
                    'kind' => $this->kind,
                    'categoryId' => $this->categoryId,
                    'note' => $note,
                ], array_merge(UpsertTransaction::rules($user), ['categoryId' => ['required', 'string', LedgerRules::owned($user, 'categories')]]), [
                    'categoryId.required' => __('Pick a category.'),
                ])->validate();

                $rule = $this->repeats ? $this->ruleInput($input) : null;

                if ($rule !== null) {
                    Validator::make($rule, UpsertBillRule::rules($user, $rule))->validate();
                }

                DB::transaction(function () use ($user, $input, $rule) {
                    (new UpsertTransaction)->handle($user, $this->editingId ?? ClientId::next('txn'), $input);

                    if ($rule !== null) {
                        (new UpsertBillRule)->handle($user, ClientId::next('bill'), $rule);
                    }
                });

                if ($rule !== null) {
                    $this->finish(__(':entry It repeats :when; Kippan will set the money aside for it.', [
                        'entry' => $this->editingId === null ? __('Entry added.') : __('Entry saved.'),
                        'when' => mb_strtolower($this->repeatDescription()),
                    ]));

                    return;
                }
            }
        } catch (ValidationException $e) {
            throw ValidationException::withMessages($this->fieldErrors($e->errors()));
        }

        $this->finish($this->editingId === null ? __('Entry added.') : __('Entry saved.'));
    }

    /**
     * "Every Monday", "Monthly on the 4th", "Every 4 December": how the entry
     * would repeat, read off its date.
     */
    public function repeatDescription(): string
    {
        try {
            $date = Day::parse($this->date);
        } catch (\Throwable) {
            $date = $this->ledger->today;
        }

        return match (Cadence::tryFrom($this->cadence) ?? Cadence::Monthly) {
            Cadence::Weekly => __('Every :day', ['day' => $date->format('l')]),
            Cadence::Monthly => __('Monthly on the :day', ['day' => $date->format('jS')]),
            Cadence::Yearly => __('Every :date', ['date' => $date->format('j F')]),
        };
    }

    /**
     * The recurring rule for an entry, starting the day after it so this one
     * is not expected again.
     *
     * @param  array<string, mixed>  $entry  The validated entry.
     * @return array<string, mixed>
     */
    private function ruleInput(array $entry): array
    {
        $date = Day::parse((string) $entry['date']);
        $cadence = Cadence::tryFrom($this->cadence) ?? Cadence::Monthly;
        $note = (string) $entry['note'];

        return [
            'name' => $note !== '' ? $note : $this->ledger->categoryName((string) $entry['categoryId']),
            'amountCents' => $entry['amountCents'],
            'accountId' => $entry['accountId'],
            'categoryId' => $entry['categoryId'],
            'cadence' => $cadence->value,
            'anchorDay' => $cadence === Cadence::Weekly ? Day::weekday($date) : Day::day($date),
            'anchorMonth' => Day::month($date),
            'startsOn' => Day::encode(Day::plus($date, 1)),
            'endsOn' => null,
            'paused' => false,
        ];
    }

    public function delete(): void
    {
        $user = $this->user();

        if ($this->transferId !== null) {
            (new DeleteTransfer)->handle($user, $this->transferId);
        } elseif ($this->editingId !== null) {
            (new DeleteTransaction)->handle($user, $this->editingId);
        } else {
            return;
        }

        $this->finish($this->transferId !== null ? __('Both sides of the transfer were deleted.') : __('Entry deleted.'));
    }

    /**
     * @return list<\App\Tallora\Data\Category>
     */
    public function pickableCategories(): array
    {
        $income = $this->kind === 'income';

        return array_values(array_filter($this->ledger->categories(), fn ($c) => $c->isIncome === $income));
    }

    private function finish(string $message): void
    {
        Flux::modal('entry')->close();
        Flux::toast(variant: 'success', text: $message);
        $this->dispatch('ledger-changed');
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    private function find(string $id): ?Txn
    {
        foreach ($this->ledger->txns() as $t) {
            if ($t->id === $id) {
                return $t;
            }
        }

        return null;
    }

    /**
     * What was typed, in cents; null when it is not a positive amount.
     */
    private function cents(): ?int
    {
        $cents = Format::parseCents($this->amount, $this->user()->currency_symbol);

        return $cents !== null && $cents > 0 ? $cents : null;
    }

    private function decimal(int $cents): string
    {
        return intdiv($cents, 100).'.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT);
    }

    /**
     * The account the last entry came from, or the first live one. Not simply
     * the first: that is the cash wallet, the account most people spend least from.
     */
    private function recentAccount(): ?string
    {
        $live = array_map(fn ($a) => $a->id, $this->ledger->liveAccounts());

        foreach ($this->ledger->txns() as $t) {
            if (in_array($t->accountId, $live, true)) {
                return $t->accountId;
            }
        }

        return $live[0] ?? null;
    }

    /**
     * The category of the most recent budgeted expense, or the first spending category.
     */
    private function recentSpendCategory(): ?string
    {
        $budgeted = array_map(fn ($e) => $e->categoryId, $this->ledger->envelopes());

        foreach ($this->ledger->txns() as $t) {
            if ($t->kind === TransactionKind::Expense && $t->categoryId !== null && in_array($t->categoryId, $budgeted, true)) {
                return $t->categoryId;
            }
        }

        foreach ($this->ledger->categories() as $c) {
            if (! $c->isIncome) {
                return $c->id;
            }
        }

        return null;
    }

    private function otherAccount(): ?string
    {
        foreach ($this->ledger->liveAccounts() as $a) {
            if ($a->id !== $this->accountId) {
                return $a->id;
            }
        }

        return null;
    }

    /**
     * Puts the actions' messages on the fields of this form.
     *
     * @param  array<string, array<int, string>>  $errors
     * @return array<string, array<int, string>>
     */
    private function fieldErrors(array $errors): array
    {
        $fields = ['fromAccountId' => 'accountId', 'amountCents' => 'amount', 'fromTransactionId' => 'amount', 'toTransactionId' => 'amount'];
        $out = [];

        foreach ($errors as $key => $messages) {
            $out[$fields[$key] ?? $key] = $messages;
        }

        return $out;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = auth()->user()->currency_symbol;
    $accounts = $ledger->liveAccounts();
    // An entry on an archived account keeps that account on offer while it is edited.
    $current = $ledger->account($accountId);
    if ($current !== null && $current->archived) {
        $accounts[] = $current;
    }
    $categories = $this->pickableCategories();
    $isTransfer = $kind === 'transfer';
    $viewingTransfer = $transferId !== null;
@endphp

<div>
    <flux:modal name="entry" class="w-full max-w-lg" data-test="entry-modal">
        <form wire:submit="save" class="space-y-5">
            <flux:heading size="lg">
                @if ($viewingTransfer)
                    {{ __('Transfer') }}
                @elseif ($editingId)
                    {{ __('Edit entry') }}
                @else
                    {{ __('Add entry') }}
                @endif
            </flux:heading>

            @if ($viewingTransfer)
                {{-- A transfer is entered as a pair and only ever deleted as one. --}}
                <div class="space-y-1 text-sm">
                    <div class="text-2xl font-bold tabular-nums">{{ Format::money((int) round((float) $amount * 100), $symbol) }}</div>
                    <flux:text>
                        {{ __('From :from to :to on :date', [
                            'from' => $ledger->account($accountId)?->name ?? '?',
                            'to' => $ledger->account($toAccountId)?->name ?? '?',
                            'date' => Format::fullDate(Day::parse($date)),
                        ]) }}
                    </flux:text>
                    @if ($note !== '')
                        <flux:text>{{ $note }}</flux:text>
                    @endif
                    <flux:text class="pt-2 text-xs">{{ __('Both sides of a transfer are deleted together, so the two accounts always stay in balance. To change it, delete it and enter it again.') }}</flux:text>
                </div>

                <div class="flex justify-end gap-2">
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Close') }}</flux:button>
                    </flux:modal.close>
                    <flux:button variant="danger" wire:click="delete" wire:confirm="{{ __('Delete both sides of this transfer?') }}" data-test="entry-delete">
                        {{ __('Delete transfer') }}
                    </flux:button>
                </div>
            @else
                <flux:radio.group wire:model.live="kind" variant="segmented" data-test="entry-kind">
                    <flux:radio value="expense" :label="__('Spent')" />
                    <flux:radio value="income" :label="__('Received')" />
                    @unless ($editingId)
                        <flux:radio value="transfer" :label="__('Transfer')" />
                    @endunless
                </flux:radio.group>

                @if ($accounts === [] || (! $isTransfer && $categories === []))
                    <flux:callout variant="warning" icon="exclamation-triangle">
                        <flux:callout.text>
                            @if ($accounts === [])
                                {{ __('There are no accounts to enter this against yet.') }}
                                <flux:link :href="route('ledger.accounts')" wire:navigate>{{ __('Add an account first') }}</flux:link>
                            @else
                                {{ __('There are no categories of this kind yet.') }}
                                <flux:link :href="route('ledger.categories')" wire:navigate>{{ __('Add a category first') }}</flux:link>
                            @endif
                        </flux:callout.text>
                    </flux:callout>
                @endif

                <div class="grid grid-cols-2 gap-4">
                    <flux:input wire:model="amount" :label="__('Amount').' ('.$symbol.')'" inputmode="decimal" placeholder="0.00" autofocus data-test="entry-amount" />
                    <flux:input wire:model.live="date" type="date" :label="__('Date')" data-test="entry-date" />
                </div>

                <div @class(['grid gap-4', 'grid-cols-2' => $isTransfer])>
                    <flux:select wire:model="accountId" :label="$isTransfer ? __('From') : __('Account')" data-test="entry-account">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($accounts as $account)
                            <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                        @endforeach
                    </flux:select>

                    @if ($isTransfer)
                        <flux:select wire:model="toAccountId" :label="__('To')" data-test="entry-to-account">
                            <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                            @foreach ($accounts as $account)
                                <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @endif
                </div>

                @unless ($isTransfer)
                    <flux:select wire:model="categoryId" :label="__('Category')" data-test="entry-category">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($categories as $category)
                            <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                @endunless

                <flux:input wire:model="note" :label="__('Note')" :placeholder="__('Optional')" data-test="entry-note" />

                @unless ($isTransfer)
                    <div class="space-y-3 rounded-lg border border-zinc-200 p-3 dark:border-zinc-700">
                        <flux:switch wire:model.live="repeats" :label="__('Repeats')" :description="__('Rent, a subscription, your pay: Kippan expects it again and sets the money aside. You still enter or import each one when it happens.')" data-test="entry-repeats" />

                        @if ($repeats)
                            <flux:radio.group wire:model.live="cadence" variant="segmented" size="sm" data-test="entry-cadence">
                                <flux:radio value="weekly" :label="__('Weekly')" />
                                <flux:radio value="monthly" :label="__('Monthly')" />
                                <flux:radio value="yearly" :label="__('Yearly')" />
                            </flux:radio.group>
                            <flux:text class="text-sm" data-test="entry-repeat-summary">
                                {{ $this->repeatDescription() }}, {{ __('from the date above.') }}
                                {{ __('Change or stop it any time on') }} <flux:link :href="route('ledger.bills')" wire:navigate>{{ __('Recurring') }}</flux:link>.
                            </flux:text>
                        @endif
                    </div>
                @endunless

                <div class="flex items-center gap-2">
                    @if ($editingId)
                        <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this entry?') }}" data-test="entry-delete">
                            {{ __('Delete') }}
                        </flux:button>
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="entry-save">
                        {{ $editingId ? __('Save') : __('Add') }}
                    </flux:button>
                </div>
            @endif
        </form>
    </flux:modal>
</div>
