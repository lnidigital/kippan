<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark:bg-zinc-900">
    <head>
        @include('partials.head', ['title' => __('Budgeting and expense tracking')])
        <meta name="description" content="{{ __('Kippan is a simple tool for budgeting and expense tracking. See what you can safely spend today, after your bills and budgets.') }}">
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100">
        @php
            $features = [
                ['sun', __('Safe to spend today'), __('One number each morning: what you can spend today without touching money set aside for bills and budgets.')],
                ['wallet', __('Budgets and goals'), __('Give each category a monthly budget, carry leftovers over, and save toward goals like a holiday or a new laptop.')],
                ['arrow-path', __('Recurring bills'), __('Rent, subscriptions and utilities are set aside before they are due, and Kippan spots repeating charges for you.')],
                ['arrow-up-tray', __('Bank imports'), __('Bring in a CSV from your bank. Duplicates are skipped and familiar merchants keep the category you gave them.')],
                ['users', __('Shared with family'), __('Invite your partner to the same ledger, comment on an entry, and @mention them when something needs a look.')],
                ['chart-bar', __('Clear insights'), __('See where the money went this month, which budgets are running low, and how your balance looks ahead.')],
            ];
        @endphp

        <header class="mx-auto flex w-full max-w-6xl items-center justify-between px-6 py-5">
            <a href="{{ route('home') }}" class="flex items-center gap-2" aria-label="Kippan">
                <span class="flex size-8 items-center justify-center rounded-md bg-zinc-900 dark:bg-white">
                    <x-app-logo-icon class="size-5 fill-current text-white dark:text-zinc-900" />
                </span>
                <span class="text-lg font-semibold">Kippan</span>
            </a>
            <nav class="flex items-center gap-2 text-sm" data-test="landing-nav">
                @auth
                    <a href="{{ route('today') }}" class="rounded-lg bg-zinc-900 px-4 py-2 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">{{ __('Open Kippan') }}</a>
                @else
                    <a href="{{ route('login') }}" class="rounded-lg px-4 py-2 font-medium text-zinc-700 hover:bg-zinc-100 dark:text-zinc-300 dark:hover:bg-zinc-800">{{ __('Log in') }}</a>
                    @if (Route::has('register'))
                        <a href="{{ route('register') }}" class="rounded-lg bg-zinc-900 px-4 py-2 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">{{ __('Sign up') }}</a>
                    @endif
                @endauth
            </nav>
        </header>

        <main>
            <section class="mx-auto grid w-full max-w-6xl items-center gap-12 px-6 pt-12 pb-20 lg:grid-cols-2 lg:pt-20">
                <div>
                    <h1 class="text-4xl font-semibold tracking-tight text-balance sm:text-5xl">
                        {{ __('Know what you can spend today.') }}
                    </h1>
                    <p class="mt-5 max-w-xl text-lg text-zinc-600 dark:text-zinc-400">
                        {{ __('Kippan is a simple tool for budgeting and expense tracking. Log what you spend, set your budgets and bills, and Kippan tells you how much is safe to spend, every day.') }}
                    </p>
                    <div class="mt-8 flex flex-wrap gap-3">
                        @auth
                            <a href="{{ route('today') }}" class="rounded-lg bg-zinc-900 px-5 py-3 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">{{ __('Open Kippan') }}</a>
                        @else
                            @if (Route::has('register'))
                                <a href="{{ route('register') }}" class="rounded-lg bg-zinc-900 px-5 py-3 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200" data-test="landing-signup">{{ __('Get started, it\'s free') }}</a>
                            @endif
                            <a href="{{ route('login') }}" class="rounded-lg border border-zinc-200 px-5 py-3 font-medium hover:bg-zinc-50 dark:border-zinc-700 dark:hover:bg-zinc-800">{{ __('Log in') }}</a>
                        @endauth
                    </div>
                </div>

                {{-- A picture of the Today screen, drawn rather than a screenshot so it stays sharp. --}}
                <div class="mx-auto w-full max-w-md" aria-hidden="true">
                    <div class="rounded-2xl border border-zinc-200 bg-white p-6 shadow-xl shadow-zinc-200/60 dark:border-zinc-700 dark:bg-zinc-800 dark:shadow-none">
                        <div class="text-sm text-zinc-500 dark:text-zinc-400">{{ __('Safe to spend today') }}</div>
                        <div class="mt-1 text-5xl font-semibold tabular-nums tracking-tight">$48.20</div>
                        <div class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('$964 left for the next 20 days, after bills and budgets') }}</div>

                        <div class="mt-6 space-y-3">
                            @foreach ([[__('Groceries'), 62, 'bg-emerald-500'], [__('Eating out'), 85, 'bg-amber-500'], [__('Transport'), 40, 'bg-indigo-500']] as [$name, $pct, $color])
                                <div>
                                    <div class="flex justify-between text-sm"><span>{{ $name }}</span><span class="text-zinc-500 tabular-nums dark:text-zinc-400">{{ $pct }}%</span></div>
                                    <div class="mt-1 h-1.5 overflow-hidden rounded-full bg-zinc-100 dark:bg-zinc-700"><div class="h-full rounded-full {{ $color }}" style="width: {{ $pct }}%"></div></div>
                                </div>
                            @endforeach
                        </div>

                        <div class="mt-6 border-t border-zinc-100 pt-4 dark:border-zinc-700">
                            <div class="text-sm font-medium">{{ __('Coming up') }}</div>
                            @foreach ([[__('Rent'), __('1 Jan'), '$1,450.00'], [__('Spotify'), __('3 Jan'), '$12.99']] as [$bill, $when, $amount])
                                <div class="mt-2 flex justify-between text-sm"><span>{{ $bill }} <span class="text-zinc-400">· {{ $when }}</span></span><span class="tabular-nums">{{ $amount }}</span></div>
                            @endforeach
                        </div>
                    </div>
                </div>
            </section>

            <section class="border-t border-zinc-100 bg-zinc-50 dark:border-zinc-800 dark:bg-zinc-950/40">
                <div class="mx-auto w-full max-w-6xl px-6 py-20">
                    <h2 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ __('Everything you need, nothing you don\'t') }}</h2>
                    <p class="mt-3 max-w-2xl text-zinc-600 dark:text-zinc-400">{{ __('No spreadsheets and no bank logins. Kippan keeps budgeting simple enough to do every day.') }}</p>

                    <div class="mt-10 grid gap-6 sm:grid-cols-2 lg:grid-cols-3" data-test="landing-features">
                        @foreach ($features as [$icon, $title, $text])
                            <div class="rounded-xl border border-zinc-200 bg-white p-6 dark:border-zinc-800 dark:bg-zinc-900">
                                <flux:icon :name="$icon" class="size-6 text-zinc-500 dark:text-zinc-400" />
                                <h3 class="mt-4 font-semibold">{{ $title }}</h3>
                                <p class="mt-2 text-sm text-zinc-600 dark:text-zinc-400">{{ $text }}</p>
                            </div>
                        @endforeach
                    </div>
                </div>
            </section>

            <section class="mx-auto w-full max-w-6xl px-6 py-20 text-center">
                <h2 class="text-2xl font-semibold tracking-tight sm:text-3xl">{{ __('Start budgeting in a few minutes') }}</h2>
                <p class="mx-auto mt-3 max-w-xl text-zinc-600 dark:text-zinc-400">{{ __('Add your accounts, pick a few budgets, and Kippan does the arithmetic.') }}</p>
                <div class="mt-8">
                    @auth
                        <a href="{{ route('today') }}" class="rounded-lg bg-zinc-900 px-5 py-3 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">{{ __('Open Kippan') }}</a>
                    @elseif (Route::has('register'))
                        <a href="{{ route('register') }}" class="rounded-lg bg-zinc-900 px-5 py-3 font-medium text-white hover:bg-zinc-700 dark:bg-white dark:text-zinc-900 dark:hover:bg-zinc-200">{{ __('Create your free account') }}</a>
                    @endauth
                </div>
            </section>
        </main>

        <footer class="border-t border-zinc-100 dark:border-zinc-800">
            <div class="mx-auto flex w-full max-w-6xl flex-wrap items-center justify-between gap-3 px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">
                <span>© {{ now()->year }} Kippan</span>
                <span class="flex items-center gap-4">
                    <span>{{ __('Budgeting and expense tracking, kept simple.') }}</span>
                    <a href="{{ route('privacy') }}" class="hover:underline">{{ __('Privacy') }}</a>
                </span>
            </div>
        </footer>

        @fluxScripts
    </body>
</html>
