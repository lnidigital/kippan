<?php

namespace App\Livewire;

use App\Models\User;
use App\Tallora\Ledger;
use App\Tallora\Today;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Computed;
use Livewire\Attributes\On;
use Livewire\Component;

/**
 * A page or dialog that shows the signed-in user's ledger: the ledger as of
 * their own today, rebuilt whenever anything on the page changes it.
 */
abstract class LedgerComponent extends Component
{
    /**
     * Whether this page sees hidden categories. Today, Activity, Budgets and
     * Insights do not; setup pages that manage everything (import, recurring
     * rules, card credits) do.
     */
    protected bool $withHidden = false;

    #[Computed]
    public function ledger(): Ledger
    {
        return Today::ledger($this->user(), $this->withHidden);
    }

    /**
     * Something was saved, here or in the entry dialog: work the figures out again.
     */
    #[On('ledger-changed')]
    public function refreshLedger(): void
    {
        unset($this->ledger);
    }

    protected function ledgerChanged(): void
    {
        unset($this->ledger);
        $this->dispatch('ledger-changed');
    }

    protected function user(): User
    {
        /** @var User */
        return Auth::user();
    }

    protected function symbol(): string
    {
        return $this->user()->organization()->currency_symbol;
    }

    /**
     * Validates input for one of the shared actions, putting each message on
     * the form field it belongs to.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $rules
     * @param  array<string, string>  $fields  Action input key => form property, where they differ.
     * @param  array<string, string>  $messages
     * @return array<string, mixed>
     */
    protected function validateFor(array $input, array $rules, array $fields = [], array $messages = []): array
    {
        $this->resetErrorBag();

        try {
            return Validator::make($input, $rules, $messages)->validate();
        } catch (ValidationException $e) {
            throw $this->onFields($e, $fields);
        }
    }

    /**
     * @param  array<string, string>  $fields
     */
    protected function onFields(ValidationException $e, array $fields): ValidationException
    {
        $out = [];

        foreach ($e->errors() as $key => $messages) {
            $out[$fields[$key] ?? $key] = $messages;
        }

        return ValidationException::withMessages($out);
    }
}
