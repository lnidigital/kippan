<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}" class="dark:bg-zinc-900">
    <head>
        @include('partials.head', ['title' => __('Privacy policy')])
        <meta name="description" content="{{ __('How Kippan handles your information.') }}">
    </head>
    <body class="min-h-screen bg-white text-zinc-900 antialiased dark:bg-zinc-900 dark:text-zinc-100">
        <header class="mx-auto flex w-full max-w-3xl items-center justify-between px-6 py-5">
            <a href="{{ route('home') }}" class="flex items-center gap-2" aria-label="Kippan">
                <span class="flex size-8 items-center justify-center rounded-md bg-zinc-900 dark:bg-white">
                    <x-app-logo-icon class="size-5 fill-current text-white dark:text-zinc-900" />
                </span>
                <span class="text-lg font-semibold">Kippan</span>
            </a>
        </header>

        <main class="mx-auto w-full max-w-3xl px-6 pb-16" data-test="privacy">
            <h1 class="text-3xl font-semibold tracking-tight">{{ __('Privacy policy') }}</h1>
            <p class="mt-2 text-sm text-zinc-500 dark:text-zinc-400">{{ __('Last updated 10 December 2026') }}</p>

            <div class="mt-8 space-y-8 leading-relaxed text-zinc-700 dark:text-zinc-300 [&_h2]:mb-2 [&_h2]:text-lg [&_h2]:font-semibold [&_h2]:text-zinc-900 dark:[&_h2]:text-zinc-100 [&_li]:ml-5 [&_li]:list-disc [&_ul]:space-y-1">
                <section>
                    <p>Kippan is a budgeting and expense tracking service, on the web at kippan.com and in the Kippan apps for iPhone and Android. This policy explains what information Kippan keeps, why, who else handles it, and what you can do about it. We do not sell your information, show ads, or track you across other apps and websites.</p>
                </section>

                <section>
                    <h2>What we keep</h2>
                    <ul>
                        <li><strong>Your account:</strong> your name, email address and password (stored only as a one-way hash). If you turn on two-factor authentication, the secret for your authenticator app and your recovery codes, encrypted.</li>
                        <li><strong>Your ledger:</strong> what you enter or import: accounts and balances, transactions with their amounts, dates, notes, categories and tags, budgets, recurring payments, card perks, and comments.</li>
                        <li><strong>Files you add:</strong> photos and documents you attach to an entry, and the CSV files you import, which are kept with your import history so you can download them again.</li>
                        <li><strong>Your phones:</strong> when you allow notifications, a push token for each phone and its name, so we can send you notifications.</li>
                        <li><strong>Service records:</strong> standard server logs, such as IP addresses and error reports, used to keep Kippan running and secure.</li>
                    </ul>
                    <p class="mt-3">Kippan never asks for your bank or card logins and does not connect to your bank. Bank data only reaches Kippan when you import a file yourself.</p>
                </section>

                <section>
                    <h2>How we use it</h2>
                    <p>Only to provide Kippan to you: to show your ledger on the web and in the apps, work out what is safe to spend, send the emails and notifications you ask for (such as invitations, password resets and @mentions), keep your account secure, and fix problems.</p>
                </section>

                <section>
                    <h2>Who can see it</h2>
                    <p>Your ledger belongs to an organization. Everyone you invite to that organization can see and change its data, and see the comments and files in it. People in other organizations cannot.</p>
                </section>

                <section>
                    <h2>Services that handle it for us</h2>
                    <p>We use these providers to run Kippan. They process information only on our behalf:</p>
                    <ul class="mt-2">
                        <li><strong>Laravel Cloud</strong> hosts the website, the app's server and the database.</li>
                        <li><strong>Amazon Web Services (S3)</strong> stores attached files and imported CSV files.</li>
                        <li><strong>Mailgun</strong> sends email.</li>
                        <li><strong>Google Firebase Cloud Messaging</strong> delivers push notifications to your phones.</li>
                        <li><strong>Anthropic</strong> reads card benefit text, only when you paste it into Read benefits, to pick out the perks. Only that text is sent, never your ledger.</li>
                    </ul>
                </section>

                <section>
                    <h2>Keeping it safe</h2>
                    <p>All connections use HTTPS. Passwords are hashed, two-factor secrets are encrypted, and you can turn on two-factor authentication and a fingerprint or Face ID lock in the app.</p>
                </section>

                <section>
                    <h2>Your choices</h2>
                    <ul>
                        <li>You can change your name, email and password at any time, on the website or in the app.</li>
                        <li>You can export your data as a backup or CSV from the app.</li>
                        <li>You can delete your account from the website (Settings) or the app (Me). That removes your account and any organization only you belong to, with its entries and files. An organization you share stays with its other members.</li>
                        <li>You can turn off notification emails, and push notifications in your phone's settings.</li>
                    </ul>
                </section>

                <section>
                    <h2>Children</h2>
                    <p>Kippan is not meant for children under 13, and we do not knowingly collect their information.</p>
                </section>

                <section>
                    <h2>Changes and contact</h2>
                    <p>If we change this policy, we will update the date above, and tell you in the app or by email when a change matters. Questions or requests: <a class="font-medium underline" href="mailto:{{ config('kippan.privacy_contact') }}">{{ config('kippan.privacy_contact') }}</a>.</p>
                </section>
            </div>
        </main>

        <footer class="border-t border-zinc-100 dark:border-zinc-800">
            <div class="mx-auto flex w-full max-w-3xl items-center justify-between px-6 py-6 text-sm text-zinc-500 dark:text-zinc-400">
                <span>© {{ now()->year }} Kippan</span>
                <a href="{{ route('home') }}" class="hover:underline">{{ __('Home') }}</a>
            </div>
        </footer>
    </body>
</html>
