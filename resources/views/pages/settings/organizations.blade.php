<?php

use App\Actions\Tallora\InviteToOrganization;
use App\Actions\Tallora\ManageOrganization;
use App\Actions\Tallora\SeedStarterLedger;
use App\Models\Organization;
use App\Models\User;
use Flux\Flux;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Title;
use Livewire\Component;

/**
 * The organizations a user belongs to: each its own ledger, shared with its
 * members. The owner renames it, invites and removes people, and deletes
 * it; a member can leave.
 */
new #[Title('Organizations')] class extends Component {
    public string $newName = '';

    public string $rename = '';

    public string $inviteEmail = '';

    public bool $mentionEmails = true;

    public function mount(): void
    {
        $this->rename = $this->user()->organization()->name;
        $this->mentionEmails = $this->user()->mention_emails ?? true;
    }

    public function updatedMentionEmails(bool $value): void
    {
        $this->user()->forceFill(['mention_emails' => $value])->save();
        Flux::toast(text: $value ? __('You will get an email when someone mentions you.') : __('No more mention emails.'));
    }

    public function create(): void
    {
        $this->validate(['newName' => ['required', 'string', 'max:255']], [], ['newName' => __('name')]);

        $user = $this->user();
        $user->createOrganization(trim($this->newName));
        (new SeedStarterLedger)->handle($user);

        $this->redirectRoute('ledger.organizations', navigate: true);
        Flux::toast(variant: 'success', text: __('Created :name. You are working in it now.', ['name' => trim($this->newName)]));
    }

    public function switchTo(int $id): void
    {
        $user = $this->user();
        $organization = $user->organizations()->findOrFail($id);
        $user->switchOrganization($organization);

        $this->redirectRoute('today', navigate: true);
    }

    public function saveName(): void
    {
        $organization = $this->owned();
        $this->validate(['rename' => ['required', 'string', 'max:255']], [], ['rename' => __('name')]);

        $organization->update(['name' => trim($this->rename)]);
        Flux::toast(variant: 'success', text: __('Renamed.'));
    }

    public function invite(): void
    {
        $organization = $this->owned();
        $this->validate(['inviteEmail' => ['required', 'email', 'max:255']], [], ['inviteEmail' => __('email')]);

        [$invitation, $sent] = (new InviteToOrganization)->handle($this->user(), $organization, $this->inviteEmail);

        $this->reset('inviteEmail');
        Flux::toast(
            variant: $sent ? 'success' : 'warning',
            text: $sent
                ? __('Invitation sent to :email.', ['email' => $invitation->email])
                : __('The email could not be sent. Copy the link below and send it to :email yourself.', ['email' => $invitation->email]),
        );
    }

    public function withdraw(int $id): void
    {
        $this->owned()->invitations()->whereKey($id)->delete();
    }

    public function removeMember(int $userId): void
    {
        $organization = $this->owned();
        abort_if($userId === $this->user()->id, 403);

        (new ManageOrganization)->removeMember($this->user(), $organization, $userId);
        Flux::toast(text: __('Removed. They can no longer see this budget.'));
    }

    /** Hands the organization to another member; you stay on as a member. */
    public function makeOwner(int $userId): void
    {
        $next = (new ManageOrganization)->transferOwnership($this->user(), $this->owned(), $userId);
        Flux::toast(variant: 'success', text: __(':name is the owner now. You are a member.', ['name' => $next->name]));
    }

    public function leave(): void
    {
        $user = $this->user();
        $organization = $user->organization();
        abort_if($organization->isOwnedBy($user), 403);

        $organization->users()->detach($user->id);
        $user->forceFill(['current_organization_id' => null])->save();

        $this->redirectRoute('today', navigate: true);
    }

    public function deleteOrganization(): void
    {
        $user = $this->user();
        $organization = $this->owned();

        if ($user->organizations()->count() < 2) {
            Flux::toast(variant: 'warning', text: __('This is your only organization. Create another before deleting it.'));

            return;
        }

        $organization->delete();
        $user->forceFill(['current_organization_id' => null])->save();

        $this->redirectRoute('today', navigate: true);
    }

    /** The current organization, which only its owner may change. */
    private function owned(): Organization
    {
        $organization = $this->user()->organization();
        abort_unless($organization->isOwnedBy($this->user()), 403);

        return $organization;
    }

    private function user(): User
    {
        /** @var User */
        return Auth::user();
    }
}; ?>

@php
    $user = auth()->user();
    $current = $user->organization();
    $isOwner = $current->isOwnedBy($user);
    $mine = $user->organizations()->withCount('users')->orderBy('organization_user.id')->get();
    $members = $current->users()->orderBy('organization_user.id')->get();
    $invitations = $current->invitations()->latest()->get();
@endphp

<section class="w-full">
    <x-pages::settings.layout :heading="__('Organizations')" :subheading="__('Each organization has its own accounts, budgets and entries. Use them to keep personal and household money apart, or to share a budget with someone.')" :wide="true">
        <div class="space-y-8">
            <section class="space-y-3" data-test="org-list">
                <flux:heading>{{ __('Yours') }}</flux:heading>
                <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                    @foreach ($mine as $organization)
                        @php($role = $organization->getRelationValue('membership')?->getAttribute('role'))
                        <div class="flex items-center gap-3 py-3" wire:key="org-{{ $organization->id }}" data-test="org-row">
                            <div class="min-w-0 flex-1">
                                <div class="truncate text-sm font-medium">{{ $organization->name }}</div>
                                <div class="text-xs text-zinc-500 dark:text-zinc-400">
                                    {{ $role === 'owner' ? __('Owner') : __('Member') }} · {{ trans_choice(':count person|:count people', $organization->users_count) }}
                                </div>
                            </div>
                            @if ($organization->id === $current->id)
                                <flux:badge size="sm" color="green">{{ __('Working in') }}</flux:badge>
                            @else
                                <flux:button size="sm" wire:click="switchTo({{ $organization->id }})" data-test="org-switch">{{ __('Switch') }}</flux:button>
                            @endif
                        </div>
                    @endforeach
                </flux:card>

                <form wire:submit="create" class="flex items-end gap-2">
                    <div class="flex-1">
                        <flux:input wire:model="newName" :label="__('New organization')" :placeholder="__('e.g. Household, My business')" data-test="org-new-name" />
                    </div>
                    <flux:button type="submit" icon="plus" data-test="org-create">{{ __('Create') }}</flux:button>
                </form>
                <flux:text class="text-xs">{{ __('A new organization starts with the usual accounts and categories, and has its own period and currency.') }}</flux:text>
            </section>

            <flux:switch wire:model.live="mentionEmails" :label="__('Email me when someone mentions me in a comment')" :description="__('For every organization you are in. Questions still show under Needs a look on Today.')" data-test="mention-emails" />

            <flux:separator />

            <section class="space-y-4" data-test="org-current">
                <flux:heading>{{ $current->name }}</flux:heading>

                @if ($isOwner)
                    <form wire:submit="saveName" class="flex items-end gap-2">
                        <div class="flex-1">
                            <flux:input wire:model="rename" :label="__('Name')" data-test="org-rename" />
                        </div>
                        <flux:button type="submit">{{ __('Rename') }}</flux:button>
                    </form>
                @endif

                <div class="space-y-2">
                    <flux:heading size="sm">{{ __('People') }}</flux:heading>
                    <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                        @foreach ($members as $member)
                            @php($role = $member->getRelationValue('membership')?->getAttribute('role'))
                            <div class="flex items-center gap-3 py-3" wire:key="member-{{ $member->id }}" data-test="org-member">
                                <flux:avatar size="sm" :name="$member->name" :initials="$member->initials()" :src="$member->avatarUrl()" />
                                <div class="min-w-0 flex-1">
                                    <div class="truncate text-sm font-medium">{{ $member->name }} @if ($member->id === $user->id)<span class="text-zinc-500">({{ __('you') }})</span>@endif</div>
                                    <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ $member->email }} · {{ $role === 'owner' ? __('Owner') : __('Member') }}</div>
                                </div>
                                @if ($isOwner && $member->id !== $user->id)
                                    <flux:button size="sm" variant="ghost" wire:click="makeOwner({{ $member->id }})" wire:confirm="{{ __('Make :name the owner? They will manage people and settings, and you will become a member.', ['name' => $member->name]) }}" data-test="org-make-owner">{{ __('Make owner') }}</flux:button>
                                    <flux:button size="sm" variant="ghost" wire:click="removeMember({{ $member->id }})" wire:confirm="{{ __('Remove :name? They will no longer see this budget.', ['name' => $member->name]) }}" data-test="org-remove">{{ __('Remove') }}</flux:button>
                                @endif
                            </div>
                        @endforeach
                    </flux:card>
                    <flux:text class="text-xs">{{ __('Members can do everything with the money: entries, budgets, accounts and imports. Only the owner can invite or remove people, hand the organization to someone else, rename it or delete it.') }}</flux:text>
                </div>

                @if ($isOwner)
                    <div class="space-y-2">
                        <form wire:submit="invite" class="flex items-end gap-2">
                            <div class="flex-1">
                                <flux:input wire:model="inviteEmail" type="email" :label="__('Invite someone')" :placeholder="__('their email address')" data-test="org-invite-email" />
                            </div>
                            <flux:button type="submit" icon="envelope" data-test="org-invite">{{ __('Invite') }}</flux:button>
                        </form>

                        @if ($invitations->isNotEmpty())
                            <flux:card class="divide-y divide-zinc-100 py-0 dark:divide-zinc-700">
                                @foreach ($invitations as $invitation)
                                    <div class="flex items-center gap-3 py-3" wire:key="invite-{{ $invitation->id }}" data-test="org-invitation">
                                        <div class="min-w-0 flex-1">
                                            <div class="truncate text-sm font-medium">{{ $invitation->email }}</div>
                                            <div class="truncate text-xs text-zinc-500 dark:text-zinc-400">{{ __('Invited, not joined yet') }}</div>
                                        </div>
                                        <flux:button size="sm" variant="ghost" icon="link" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($invitation->url()) }}); $flux.toast({ text: '{{ __('Link copied.') }}' })" data-test="org-copy-link">{{ __('Copy link') }}</flux:button>
                                        <flux:button size="sm" variant="ghost" wire:click="withdraw({{ $invitation->id }})" data-test="org-withdraw">{{ __('Withdraw') }}</flux:button>
                                    </div>
                                @endforeach
                            </flux:card>
                        @endif
                    </div>
                @endif

                <div class="pt-2">
                    @if ($isOwner)
                        <flux:button variant="danger" size="sm" icon="trash" wire:click="deleteOrganization" wire:confirm="{{ __('Delete :name and everything in it — accounts, budgets, entries — for everyone in it? This cannot be undone.', ['name' => $current->name]) }}" data-test="org-delete">
                            {{ __('Delete :name', ['name' => $current->name]) }}
                        </flux:button>
                    @else
                        <flux:button variant="ghost" size="sm" icon="arrow-right-start-on-rectangle" wire:click="leave" wire:confirm="{{ __('Leave :name? You will no longer see its budget.', ['name' => $current->name]) }}" data-test="org-leave">
                            {{ __('Leave :name', ['name' => $current->name]) }}
                        </flux:button>
                    @endif
                </div>
            </section>
        </div>
    </x-pages::settings.layout>
</section>
