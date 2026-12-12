<div class="flex items-start max-md:flex-col">
    <div class="me-10 w-full pb-4 md:w-[220px]">
        <flux:navlist aria-label="{{ __('Settings') }}">
            <flux:navlist.group :heading="__('Ledger')">
                <flux:navlist.item :href="route('ledger.accounts')" :current="request()->routeIs('ledger.accounts')" wire:navigate data-test="nav-accounts">{{ __('Accounts') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.categories')" :current="request()->routeIs('ledger.categories')" wire:navigate data-test="nav-categories">{{ __('Categories') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.bills')" :current="request()->routeIs('ledger.bills')" wire:navigate data-test="nav-recurring">{{ __('Recurring') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.perks')" :current="request()->routeIs('ledger.perks')" wire:navigate data-test="nav-perks">{{ __('Card perks') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.rules')" :current="request()->routeIs('ledger.rules')" wire:navigate data-test="nav-rules">{{ __('Rules') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.settings')" :current="request()->routeIs('ledger.settings')" wire:navigate data-test="nav-ledger-settings">{{ __('Period & currency') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.import')" :current="request()->routeIs('ledger.import')" wire:navigate data-test="nav-import">{{ __('Import') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.data')" :current="request()->routeIs('ledger.data')" wire:navigate data-test="nav-data">{{ __('Backup & data') }}</flux:navlist.item>
                <flux:navlist.item :href="route('ledger.organizations')" :current="request()->routeIs('ledger.organizations')" wire:navigate data-test="nav-organizations">{{ __('Organizations') }}</flux:navlist.item>
            </flux:navlist.group>
            <flux:navlist.group :heading="__('You')" class="mt-4">
                <flux:navlist.item :href="route('profile.edit')" wire:navigate>{{ __('Profile') }}</flux:navlist.item>
                <flux:navlist.item :href="route('security.edit')" wire:navigate>{{ __('Security') }}</flux:navlist.item>
                <flux:navlist.item :href="route('appearance.edit')" wire:navigate>{{ __('Appearance') }}</flux:navlist.item>
            </flux:navlist.group>
        </flux:navlist>
    </div>

    <flux:separator class="md:hidden" />

    <div class="flex-1 self-stretch max-md:pt-6">
        <flux:heading>{{ $heading ?? '' }}</flux:heading>
        <flux:subheading>{{ $subheading ?? '' }}</flux:subheading>

        <div @class(['mt-5 w-full', 'max-w-3xl' => $wide ?? false, 'max-w-lg' => ! ($wide ?? false)])>
            {{ $slot }}
        </div>
    </div>
</div>
