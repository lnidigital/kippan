<?php

use App\Actions\Tallora\DeleteBillRule;
use App\Actions\Tallora\UpsertBillRule;
use App\Enums\Cadence;
use App\Livewire\LedgerComponent;
use App\Tallora\ClientId;
use App\Tallora\Data\BillRule;
use App\Tallora\Day;
use App\Tallora\Format;
use App\Tallora\Recurring\RecurringFinder;
use App\Tallora\Recurring\Suggestion;
use Flux\Flux;
use Livewire\Attributes\Title;

/**
 * The rules that drive the projection: rent, subscriptions, a salary. A rule
 * never writes an entry itself; it only says what will move, and when.
 * Mirrors the app's bills and bill-edit screens.
 */
new #[Title('Recurring')] class extends LedgerComponent {
    /** Sees hidden categories: rules for hidden categories are still managed here. */
    protected bool $withHidden = true;

    private const WEEKDAYS = ['Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday', 'Sunday'];

    private const MONTHS = ['January', 'February', 'March', 'April', 'May', 'June', 'July', 'August', 'September', 'October', 'November', 'December'];

    public ?string $ruleId = null;
    public string $name = '';
    /** out or in. */
    public string $direction = 'out';
    public string $amount = '';
    public string $cadence = 'monthly';
    public int $anchorDay = 1;
    public int $anchorMonth = 1;
    public ?string $accountId = null;
    public ?string $categoryId = null;
    public bool $paused = false;

    public function create(): void
    {
        $ledger = $this->ledger;

        $this->resetErrorBag();
        $this->reset('ruleId', 'name', 'amount', 'paused');
        $this->direction = 'out';
        $this->cadence = 'monthly';
        $this->anchorDay = Day::day($ledger->today);
        $this->anchorMonth = Day::month($ledger->today);
        $this->accountId = $ledger->liveAccounts()[0]->id ?? null;
        $this->categoryId = $this->categoriesFor(true)[0]->id ?? null;

        Flux::modal('rule')->show();
    }

    public function edit(string $id): void
    {
        $rule = $this->find($id);

        if ($rule === null) {
            return;
        }

        $this->resetErrorBag();
        $this->ruleId = $rule->id;
        $this->name = $rule->name;
        $this->direction = $rule->amountCents < 0 ? 'out' : 'in';
        $this->amount = Format::decimal(abs($rule->amountCents));
        $this->cadence = $rule->cadence->value;
        $this->anchorDay = $rule->anchorDay;
        $this->anchorMonth = $rule->anchorMonth;
        $this->accountId = $rule->accountId;
        $this->categoryId = $rule->categoryId;
        $this->paused = $rule->paused;

        Flux::modal('rule')->show();
    }

    public function updatedDirection(): void
    {
        // A category from the other side of the ledger would be silently wrong.
        $ids = array_map(fn ($c) => $c->id, $this->categoriesFor($this->direction === 'out'));

        if (! in_array($this->categoryId, $ids, true)) {
            $this->categoryId = $ids[0] ?? null;
        }
    }

    public function updatedCadence(string $value): void
    {
        if ($value === 'weekly') {
            $this->anchorDay = min($this->anchorDay, 7);
        }
    }

    public function save(): void
    {
        $existing = $this->ruleId === null ? null : $this->find($this->ruleId);
        $cents = Format::parseCents($this->amount, $this->symbol());

        $raw = [
            'name' => trim($this->name),
            'amountCents' => $cents === null || $cents === 0 ? null : ($this->direction === 'out' ? -$cents : $cents),
            'accountId' => $this->accountId,
            'categoryId' => $this->categoryId ?: null,
            'cadence' => $this->cadence,
            'anchorDay' => $this->anchorDay,
            'anchorMonth' => $this->anchorMonth,
            'startsOn' => Day::encode($existing?->startsOn ?? $this->ledger->today),
            'endsOn' => $existing?->endsOn ? Day::encode($existing->endsOn) : null,
            'paused' => $this->paused,
        ];

        $input = $this->validateFor($raw, UpsertBillRule::rules($this->user(), $raw), ['amountCents' => 'amount'], [
            'amountCents.required' => __('Enter an amount, like 950 or 12.99.'),
        ]);

        (new UpsertBillRule)->handle($this->user(), $this->ruleId ?? ClientId::next('bill'), $input);

        Flux::modal('rule')->close();
        Flux::toast(variant: 'success', text: $existing ? __('Rule saved.') : __('Rule added.'));
        $this->ledgerChanged();
    }

    /**
     * Charges that repeat in the entries, with no rule yet or a rule at an old price.
     *
     * @return list<Suggestion>
     */
    public function suggestions(): array
    {
        $dismissed = $this->user()->recurringDismissals()->pluck('key')->all();

        return (new RecurringFinder($this->ledger, $dismissed))->find();
    }

    public function acceptSuggestion(string $key): void
    {
        $suggestion = collect($this->suggestions())->firstWhere('key', $key);

        if ($suggestion === null) {
            return;
        }

        if ($suggestion->kind === Suggestion::PRICE) {
            $rule = $this->find((string) $suggestion->ruleId);

            if ($rule === null) {
                return;
            }

            (new UpsertBillRule)->handle($this->user(), $rule->id, [
                'name' => $rule->name,
                'amountCents' => $suggestion->amountCents,
                'accountId' => $rule->accountId,
                'categoryId' => $rule->categoryId,
                'cadence' => $rule->cadence->value,
                'anchorDay' => $rule->anchorDay,
                'anchorMonth' => $rule->anchorMonth,
                'startsOn' => Day::encode($rule->startsOn),
                'endsOn' => $rule->endsOn ? Day::encode($rule->endsOn) : null,
                'paused' => $rule->paused,
            ]);

            Flux::toast(variant: 'success', text: __(':name updated to :amount.', ['name' => $rule->name, 'amount' => Format::money(abs($suggestion->amountCents), $this->symbol())]));
        } else {
            (new UpsertBillRule)->handle($this->user(), ClientId::next('bill'), [
                'name' => $suggestion->name,
                'amountCents' => $suggestion->amountCents,
                'accountId' => $suggestion->accountId,
                'categoryId' => $suggestion->categoryId,
                'cadence' => $suggestion->cadence->value,
                'anchorDay' => $suggestion->anchorDay,
                'anchorMonth' => $suggestion->anchorMonth,
                // From the day after the last charge, so the ones already entered are not expected again.
                'startsOn' => Day::encode(Day::plus($suggestion->lastDate, 1)),
                'endsOn' => null,
                'paused' => false,
            ]);

            Flux::toast(variant: 'success', text: __(':name added to Recurring.', ['name' => $suggestion->name]));
        }

        $this->ledgerChanged();
    }

    public function dismissSuggestion(string $key): void
    {
        $this->user()->recurringDismissals()->firstOrCreate(['key' => $key]);
        $this->ledgerChanged();
    }

    public function togglePause(string $id): void
    {
        $rule = $this->find($id);

        if ($rule === null) {
            return;
        }

        (new UpsertBillRule)->handle($this->user(), $rule->id, [
            'name' => $rule->name,
            'amountCents' => $rule->amountCents,
            'accountId' => $rule->accountId,
            'categoryId' => $rule->categoryId,
            'cadence' => $rule->cadence->value,
            'anchorDay' => $rule->anchorDay,
            'anchorMonth' => $rule->anchorMonth,
            'startsOn' => Day::encode($rule->startsOn),
            'endsOn' => $rule->endsOn ? Day::encode($rule->endsOn) : null,
            'paused' => ! $rule->paused,
        ]);

        $this->ledgerChanged();
    }

    public function delete(): void
    {
        if ($this->ruleId === null) {
            return;
        }

        (new DeleteBillRule)->handle($this->user(), $this->ruleId);

        Flux::modal('rule')->close();
        Flux::toast(text: __('Rule deleted.'));
        $this->ledgerChanged();
    }

    /**
     * @return list<\App\Tallora\Data\Category>
     */
    public function categoriesFor(bool $outgoing): array
    {
        return array_values(array_filter($this->ledger->categories(), fn ($c) => $c->isIncome !== $outgoing));
    }

    /**
     * The next few dates the rule being edited falls on, so it can be checked before it is saved.
     *
     * @return list<\DateTimeImmutable>
     */
    public function preview(): array
    {
        $cents = Format::parseCents($this->amount, $this->symbol());
        $cadence = Cadence::tryFrom($this->cadence);

        if (trim($this->name) === '' || ! $cents || $cadence === null || $this->paused) {
            return [];
        }

        $max = $cadence === Cadence::Weekly ? 7 : 31;
        $today = $this->ledger->today;
        $existing = $this->ruleId === null ? null : $this->find($this->ruleId);
        $draft = new BillRule(
            id: 'draft',
            name: $this->name,
            amountCents: $cents,
            accountId: (string) $this->accountId,
            cadence: $cadence,
            anchorDay: max(1, min($max, $this->anchorDay)),
            startsOn: $existing?->startsOn ?? $today,
            anchorMonth: max(1, min(12, $this->anchorMonth)),
            endsOn: $existing?->endsOn,
        );

        $dates = array_map(fn ($o) => $o->date, $this->ledger->engine()->occurrences($draft, $today, Day::plus($today, 400)));

        return array_slice($dates, 0, 4);
    }

    public function describe(BillRule $rule): string
    {
        if ($rule->paused) {
            return __('Paused — no dates until you resume it');
        }

        $cadence = match ($rule->cadence) {
            Cadence::Weekly => __('Every :day', ['day' => self::WEEKDAYS[max(1, min(7, $rule->anchorDay)) - 1]]),
            Cadence::Monthly => __('Monthly on the :day', ['day' => $this->ordinal($rule->anchorDay)]),
            Cadence::Yearly => __('Every :month :day', ['month' => self::MONTHS[max(1, min(12, $rule->anchorMonth)) - 1], 'day' => $this->ordinal($rule->anchorDay)]),
        };

        $today = $this->ledger->today;
        $next = $this->ledger->engine()->occurrences($rule, $today, Day::plus($today, 400))[0] ?? null;

        return $next ? $cadence.' · '.__('next :date', ['date' => Format::shortDate($next->date)]) : $cadence;
    }

    /** `1st`, `2nd`, `11th`, `31st`. */
    public function ordinal(int $day): string
    {
        if ($day >= 11 && $day <= 13) {
            return $day.'th';
        }

        return $day.match ($day % 10) { 1 => 'st', 2 => 'nd', 3 => 'rd', default => 'th' };
    }

    /** @return list<string> */
    public function weekdays(): array
    {
        return self::WEEKDAYS;
    }

    /** @return list<string> */
    public function months(): array
    {
        return self::MONTHS;
    }

    private function find(string $id): ?BillRule
    {
        foreach ($this->ledger->bills() as $rule) {
            if ($rule->id === $id) {
                return $rule;
            }
        }

        return null;
    }
}; ?>

@php
    $ledger = $this->ledger;
    $symbol = $this->symbol();
    $rules = $ledger->bills();
    $next30 = array_sum(array_map(fn ($o) => $o->amountCents(), $ledger->upcoming(30)));
    $accounts = $ledger->liveAccounts();
    $current = $ledger->account($accountId);
    if ($current !== null && $current->archived) {
        $accounts[] = $current;
    }
    $preview = $this->preview();
    $suggestions = $this->suggestions();
@endphp

<section class="w-full">
    @include('partials.settings-heading')

    <x-pages::settings.layout :heading="__('Recurring')" :subheading="__('Rent, subscriptions and your salary. Kippan uses these to set aside bills from what is safe to spend and to project your balance. A rule never enters anything by itself.')" :wide="true">
        <div class="space-y-6">
            @if ($suggestions !== [])
                <section class="space-y-3" data-test="suggestions">
                    <div>
                        <flux:heading>{{ __('Found in your entries') }}</flux:heading>
                        <flux:text class="text-sm">{{ __('These repeat at a steady interval. Add them so Kippan sets the money aside before it goes.') }}</flux:text>
                    </div>

                    @foreach ($suggestions as $suggestion)
                        @php
                            $cadenceText = match ($suggestion->cadence) {
                                Cadence::Weekly => __('every :day', ['day' => $this->weekdays()[$suggestion->anchorDay - 1]]),
                                Cadence::Monthly => __('monthly on the :day', ['day' => $this->ordinal($suggestion->anchorDay)]),
                                Cadence::Yearly => __('every :month :day', ['month' => $this->months()[$suggestion->anchorMonth - 1], 'day' => $this->ordinal($suggestion->anchorDay)]),
                            };
                            $account = $ledger->account($suggestion->accountId)?->name ?? '';
                        @endphp
                        <flux:card class="flex items-center gap-4 py-3" wire:key="suggestion-{{ md5($suggestion->key) }}" data-test="suggestion">
                            <div class="min-w-0 flex-1">
                                <div class="flex items-center gap-2">
                                    <span class="truncate font-medium">{{ $suggestion->name }}</span>
                                    @if ($suggestion->kind === Suggestion::PRICE)
                                        <flux:badge size="sm" color="amber">{{ __('Price changed') }}</flux:badge>
                                    @elseif ($suggestion->priceChanged())
                                        <flux:badge size="sm" color="amber">{{ __('New price') }}</flux:badge>
                                    @endif
                                </div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    @if ($suggestion->kind === Suggestion::PRICE)
                                        {{ __('Your rule says :old; the last charge, on :date, was :new.', ['old' => Format::money(abs($suggestion->previousCents ?? 0), $symbol), 'new' => Format::money(abs($suggestion->amountCents), $symbol), 'date' => Format::shortDate($suggestion->lastDate)]) }}
                                    @else
                                        {{ ucfirst($cadenceText) }} · {{ $account }} · {{ __(':count since :date', ['count' => Format::plural($suggestion->count, 'charge'), 'date' => Format::shortDate($suggestion->firstDate)]) }}
                                        @if ($suggestion->priceChanged())
                                            · {{ __('was :old', ['old' => Format::money(abs((int) $suggestion->previousCents), $symbol)]) }}
                                        @endif
                                        @if ($suggestion->nextDate)
                                            · {{ __('next around :date', ['date' => Format::shortDate($suggestion->nextDate)]) }}
                                        @endif
                                    @endif
                                </div>
                            </div>
                            <div @class(['font-semibold tabular-nums', 'text-[#B0483B] dark:text-[#E08A7C]' => $suggestion->amountCents < 0, 'text-[#2E8C7A] dark:text-[#6FC7B2]' => $suggestion->amountCents > 0])>
                                {{ Format::money($suggestion->amountCents, $symbol, true) }}
                            </div>
                            <flux:button size="sm" variant="primary" wire:click="acceptSuggestion({{ \Illuminate\Support\Js::from($suggestion->key) }})" data-test="suggestion-accept">
                                {{ $suggestion->kind === Suggestion::PRICE ? __('Update') : __('Add') }}
                            </flux:button>
                            <flux:button size="sm" variant="ghost" wire:click="dismissSuggestion({{ \Illuminate\Support\Js::from($suggestion->key) }})" data-test="suggestion-dismiss">
                                {{ $suggestion->kind === Suggestion::PRICE ? __('Ignore') : __('Not recurring') }}
                            </flux:button>
                        </flux:card>
                    @endforeach
                </section>
            @endif

            @if ($rules !== [])
                <div class="flex items-baseline justify-between">
                    <flux:text>{{ __('Next 30 days, in and out') }}</flux:text>
                    <span @class(['font-semibold tabular-nums', 'text-[#B0483B] dark:text-[#E08A7C]' => $next30 < 0, 'text-[#2E8C7A] dark:text-[#6FC7B2]' => $next30 > 0]) data-test="recurring-net">{{ Format::money($next30, $symbol, true) }}</span>
                </div>
            @endif

            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                @forelse ($rules as $rule)
                    <div class="flex items-center gap-2" wire:key="rule-{{ $rule->id }}">
                        <button type="button" class="min-w-0 flex-1 text-left" wire:click="edit(@js($rule->id))" data-test="rule-row">
                            <x-ledger.row :title="$rule->name" :subtitle="$this->describe($rule)" :cents="$rule->amountCents" :symbol="$symbol" :neutral="$rule->paused" icon="arrow-path" />
                        </button>
                        <flux:button size="sm" variant="ghost" :icon="$rule->paused ? 'play' : 'pause'" wire:click="togglePause({{ \Illuminate\Support\Js::from($rule->id) }})" :tooltip="$rule->paused ? __('Resume') : __('Pause')" data-test="rule-pause" />
                    </div>
                @empty
                    <flux:text class="py-4">{{ __('No rules yet. Add rent, a subscription or your salary and Kippan can start telling you what is safe to spend.') }}</flux:text>
                @endforelse
            </flux:card>

            <flux:button icon="plus" wire:click="create" data-test="rule-add">{{ __('Add rule') }}</flux:button>
        </div>

        <flux:modal name="rule" class="w-full max-w-lg" data-test="rule-modal">
            <form wire:submit="save" class="space-y-5">
                <flux:heading size="lg">{{ $ruleId ? __('Edit rule') : __('New rule') }}</flux:heading>

                <flux:input wire:model.live.debounce.400ms="name" :label="__('What is it')" :placeholder="__('e.g. Rent, Netflix, Salary')" data-test="rule-name" />

                <div class="grid grid-cols-2 gap-4">
                    <flux:radio.group wire:model.live="direction" :label="__('Direction')" variant="segmented" data-test="rule-direction">
                        <flux:radio value="out" :label="__('Goes out')" />
                        <flux:radio value="in" :label="__('Comes in')" />
                    </flux:radio.group>
                    <flux:input wire:model.live.debounce.400ms="amount" :label="__('Amount').' ('.$symbol.')'" inputmode="decimal" placeholder="0.00" data-test="rule-amount" />
                </div>

                <div class="grid grid-cols-3 gap-4">
                    <flux:select wire:model.live="cadence" :label="__('How often')" data-test="rule-cadence">
                        <flux:select.option value="weekly">{{ __('Weekly') }}</flux:select.option>
                        <flux:select.option value="monthly">{{ __('Monthly') }}</flux:select.option>
                        <flux:select.option value="yearly">{{ __('Yearly') }}</flux:select.option>
                    </flux:select>

                    @if ($cadence === 'weekly')
                        <flux:select wire:model.live="anchorDay" :label="__('Day of the week')" class="col-span-2" data-test="rule-day">
                            @foreach ($this->weekdays() as $i => $weekday)
                                <flux:select.option :value="$i + 1">{{ $weekday }}</flux:select.option>
                            @endforeach
                        </flux:select>
                    @else
                        @if ($cadence === 'yearly')
                            <flux:select wire:model.live="anchorMonth" :label="__('Month')" data-test="rule-month">
                                @foreach ($this->months() as $i => $month)
                                    <flux:select.option :value="$i + 1">{{ $month }}</flux:select.option>
                                @endforeach
                            </flux:select>
                        @endif
                        <flux:select wire:model.live="anchorDay" :label="__('Day of the month')" :class="$cadence === 'monthly' ? 'col-span-2' : ''" data-test="rule-day">
                            @for ($d = 1; $d <= 31; $d++)
                                <flux:select.option :value="$d">{{ $this->ordinal($d) }}</flux:select.option>
                            @endfor
                        </flux:select>
                    @endif
                </div>
                @if ($cadence !== 'weekly' && $anchorDay > 28)
                    <flux:text class="-mt-3 text-xs">{{ __('Months that are shorter than this use their last day — the 28th or 29th in February.') }}</flux:text>
                @endif

                <div class="grid grid-cols-2 gap-4">
                    <flux:select wire:model="accountId" :label="__('Account')" data-test="rule-account">
                        <flux:select.option value="">{{ __('Choose…') }}</flux:select.option>
                        @foreach ($accounts as $account)
                            <flux:select.option :value="$account->id">{{ $account->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                    <flux:select wire:model="categoryId" :label="__('Category')" data-test="rule-category">
                        <flux:select.option value="">{{ __('None') }}</flux:select.option>
                        @foreach ($this->categoriesFor($direction === 'out') as $category)
                            <flux:select.option :value="$category->id">{{ $category->name }}</flux:select.option>
                        @endforeach
                    </flux:select>
                </div>

                @if ($ruleId)
                    <flux:switch wire:model.live="paused" :label="__('Paused')" :description="__('A paused rule has no dates until you resume it.')" />
                @endif

                <div>
                    <flux:heading size="sm" class="mb-1">{{ __('Next few dates') }}</flux:heading>
                    @if ($preview === [])
                        <flux:text class="text-sm">{{ $paused ? __('Paused — no dates until you resume it.') : __('Fill in a name and an amount and the dates appear here.') }}</flux:text>
                    @else
                        <div class="flex flex-wrap gap-2" data-test="rule-preview">
                            @foreach ($preview as $date)
                                <flux:badge size="sm">{{ Format::dayDate($date) }}</flux:badge>
                            @endforeach
                        </div>
                    @endif
                </div>

                <div class="flex items-center gap-2">
                    @if ($ruleId)
                        <flux:button variant="ghost" icon="trash" wire:click="delete" wire:confirm="{{ __('Delete this rule?') }}" data-test="rule-delete">{{ __('Delete') }}</flux:button>
                    @endif
                    <flux:spacer />
                    <flux:modal.close>
                        <flux:button variant="ghost">{{ __('Cancel') }}</flux:button>
                    </flux:modal.close>
                    <flux:button type="submit" variant="primary" data-test="rule-save">{{ $ruleId ? __('Save rule') : __('Add rule') }}</flux:button>
                </div>
            </form>
        </flux:modal>
    </x-pages::settings.layout>
</section>
