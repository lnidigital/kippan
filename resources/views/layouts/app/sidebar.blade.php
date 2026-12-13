<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark">
    <head>
        @include('partials.head')
    </head>
    <body class="min-h-screen bg-white dark:bg-zinc-800">
        <flux:sidebar sticky collapsible="mobile" class="border-e border-zinc-200 bg-zinc-50 dark:border-zinc-700 dark:bg-zinc-900">
            <flux:sidebar.header>
                <x-app-logo :sidebar="true" href="{{ route('today') }}" wire:navigate.hover />
                <flux:sidebar.collapse class="lg:hidden" />
            </flux:sidebar.header>

            @php($workingIn = auth()->user()->organization())
            <flux:dropdown class="px-1" data-test="org-switcher">
                <flux:button variant="subtle" icon="building-office-2" icon:trailing="chevron-up-down" class="w-full justify-start! truncate">
                    {{ $workingIn->name }}
                </flux:button>
                <flux:menu class="min-w-56">
                    <flux:menu.heading>{{ __('Organizations') }}</flux:menu.heading>
                    @foreach (auth()->user()->organizations()->orderBy('organization_user.id')->get() as $organization)
                        <form method="POST" action="{{ route('organizations.switch', $organization->id) }}">
                            @csrf
                            <flux:menu.item type="submit" :icon="$organization->id === $workingIn->id ? 'check' : null" class="w-full" data-test="org-switch-item">
                                {{ $organization->name }}
                            </flux:menu.item>
                        </form>
                    @endforeach
                    <flux:menu.separator />
                    <flux:menu.item icon="cog-6-tooth" :href="route('ledger.organizations')" wire:navigate>{{ __('Manage organizations') }}</flux:menu.item>
                </flux:menu>
            </flux:dropdown>

            <flux:sidebar.nav>
                <flux:sidebar.group class="grid">
                    <flux:sidebar.item icon="sun" :href="route('today')" :current="request()->routeIs('today')" wire:navigate.hover data-test="nav-today">
                        {{ __('Today') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="list-bullet" :href="route('activity')" :current="request()->routeIs('activity')" wire:navigate.hover data-test="nav-activity">
                        {{ __('Activity') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="wallet" :href="route('budgets')" :current="request()->routeIs('budgets')" wire:navigate.hover data-test="nav-budgets">
                        {{ __('Budgets') }}
                    </flux:sidebar.item>
                    <flux:sidebar.item icon="chart-bar" :href="route('insights')" :current="request()->routeIs('insights')" wire:navigate.hover data-test="nav-insights">
                        {{ __('Insights') }}
                    </flux:sidebar.item>
                    @if (auth()->user()->organization()->cardPerks()->exists())
                        <flux:sidebar.item icon="gift" :href="route('perks')" :current="request()->routeIs('perks')" wire:navigate.hover data-test="nav-perks">
                            {{ __('Perks') }}
                        </flux:sidebar.item>
                    @endif
                    <flux:sidebar.item icon="bell" :href="route('notifications')" :current="request()->routeIs('notifications')" wire:navigate data-test="nav-notifications">
                        <span class="flex items-center gap-2">
                            {{ __('Notifications') }}
                            @if (auth()->user()->unreadNotifications()->exists())
                                <span class="size-2 rounded-full bg-red-500" title="{{ __('New notifications') }}" data-test="nav-notifications-dot"></span>
                            @endif
                        </span>
                    </flux:sidebar.item>
                </flux:sidebar.group>
            </flux:sidebar.nav>

            <flux:spacer />

            <flux:sidebar.nav>
                <flux:sidebar.item icon="user" :href="route('ledger.accounts')" :current="request()->routeIs('profile.edit', 'appearance.edit', 'security.edit', 'ledger.*')" wire:navigate.hover data-test="nav-me">
                    {{ __('Me') }}
                </flux:sidebar.item>
            </flux:sidebar.nav>

            <x-desktop-user-menu class="hidden lg:block" :name="auth()->user()->name" />
        </flux:sidebar>

        <!-- Mobile User Menu -->
        <flux:header class="lg:hidden">
            <flux:sidebar.toggle class="lg:hidden" icon="bars-2" inset="left" />

            <flux:spacer />

            <flux:dropdown position="top" align="end">
                <flux:profile
                    :avatar="auth()->user()->avatarUrl()"
                    :initials="auth()->user()->initials()"
                    icon-trailing="chevron-down"
                />

                <flux:menu>
                    <flux:menu.radio.group>
                        <div class="p-0 text-sm font-normal">
                            <div class="flex items-center gap-2 px-1 py-1.5 text-start text-sm">
                                <flux:avatar
                                    :src="auth()->user()->avatarUrl()"
                                    :name="auth()->user()->name"
                                    :initials="auth()->user()->initials()"
                                />

                                <div class="grid flex-1 text-start text-sm leading-tight">
                                    <flux:heading class="truncate">{{ auth()->user()->name }}</flux:heading>
                                    <flux:text class="truncate">{{ auth()->user()->email }}</flux:text>
                                </div>
                            </div>
                        </div>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <flux:menu.radio.group>
                        <flux:menu.item :href="route('profile.edit')" icon="cog" wire:navigate>
                            {{ __('Settings') }}
                        </flux:menu.item>
                    </flux:menu.radio.group>

                    <flux:menu.separator />

                    <form method="POST" action="{{ route('logout') }}" class="w-full">
                        @csrf
                        <flux:menu.item
                            as="button"
                            type="submit"
                            icon="arrow-right-start-on-rectangle"
                            class="w-full cursor-pointer"
                            data-test="logout-button"
                        >
                            {{ __('Log out') }}
                        </flux:menu.item>
                    </form>
                </flux:menu>
            </flux:dropdown>
        </flux:header>

        {{ $slot }}

        @persist('toast')
            <flux:toast.group>
                <flux:toast />
            </flux:toast.group>
        @endpersist

        @fluxScripts

        {{-- The day on the user's own calendar decides every figure, so the
             browser reports its zone. A change reloads the page once so the
             figures are worked out for the right day. --}}
        <script data-navigate-once>
            (() => {
                const zone = Intl.DateTimeFormat().resolvedOptions().timeZone;
                if (!zone || zone === @js(auth()->user()->timezone)) return;
                fetch(@js(route('timezone')), {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                        'Accept': 'application/json',
                        'X-CSRF-TOKEN': @js(csrf_token()),
                    },
                    body: JSON.stringify({ timezone: zone }),
                })
                    .then((response) => (response.ok ? response.json() : null))
                    .then((result) => { if (result?.changed) window.location.reload(); });
            })();
        </script>
    </body>
</html>
