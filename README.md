# Kippan

Kippan is a personal budgeting app. It tells you how much you can safely spend today, based on your budgets (a spending allowance per category for each budget period) and the bills still to come.

This repository is Kippan's backend and web app:

- **Web app:** Livewire pages for desktop browsers. They cover Today, Activity, Budgets, Insights, and the setup pages under Me: accounts, categories, recurring bills, bank CSV import, and backup.
- **API:** `/api/v1`, used by the Kippan phone app (Flutter, kept in a separate project). The phone app and the web app read and write the same data.

Production runs on Laravel Cloud at https://kippan.com.

## Stack

- PHP 8.3+, Laravel 13
- Livewire 4 with Flux UI, Tailwind CSS 4, Vite
- Fortify for web sign-in, Sanctum tokens for the API
- SQLite locally
- PHPUnit, Pint and Larastan

## Getting started

Requirements: PHP 8.3+, Composer, Node.js and npm. [Laravel Herd](https://herd.laravel.com) serves the site at https://kippan.test with no extra setup.

```bash
git clone https://github.com/lnidigital/kippan.git
cd kippan
composer setup
```

`composer setup` does the following:

1. installs PHP packages;
2. creates `.env` from `.env.example` and generates an app key;
3. runs the migrations;
4. seeds the database, which creates the admin login and asks whether to add test data (see [Test data](#test-data));
5. installs npm packages and builds the front end.

Then start the development processes:

```bash
composer dev
```

Open https://kippan.test with Herd and sign in.

### Local login

| Email | Password |
|---|---|
| `admin@admin.com` | `password` |

The seeder creates this account in local and testing environments only. It refuses to run in production, because the password is public.

## Test data

By default, the admin account starts with the same starter set every new user gets: two accounts (Everyday and Cash) and 11 categories. For something more realistic to click through, add test data.

| Command | What it does |
|---|---|
| `php artisan db:seed` | Creates `admin@admin.com` if it's missing, then asks whether to add test data. The default answer is no, which gives the admin account the starter set. Running it again never creates a second admin. |
| `SEED_TEST_DATA=true php artisan db:seed` | Same, but adds test data without asking. Useful in scripts. `SEED_TEST_DATA=false` skips it without asking. |
| `php artisan db:seed --class=TestLedgerSeeder` | Adds test data to the existing admin account only, replacing whatever that account had. Run it again to refresh the dates so the data ends today. |
| `php artisan migrate:fresh --seed` | Deletes every table, runs the migrations again, then seeds as `db:seed` does. Use it to start over from nothing. |

**What the test data holds:** about three months of entries for the admin account, ending today. It is made up but realistic.

- **Accounts:** Chase Checking, a Chase Freedom credit card, Savings and Cash, each with an opening balance.
- **Categories:** the 11 starter categories plus Subscriptions, Vacation and Car.
- **Budgets:**
  - six budgets; Groceries and Fun carry leftovers forward;
  - two goals: Vacation, $3,000 by a target date, and Car, $1,200 with no date.
- **Recurring rules:** rent, two paychecks a month, internet, phone, Spotify and yearly car insurance.
- **Day-to-day spending:** groceries, eating out, coffee, gas, rides, shopping, entertainment, pharmacy and home, plus occasional freelance income.
- **Transfers:** monthly card payments, savings deposits and ATM withdrawals.
- **Suggestions on the Recurring page:**
  - Netflix and Planet Fitness charge every month without a rule, so Recurring suggests adding them.
  - Spotify's rule is $11.99 but recent charges are $12.99, so it shows **Price changed**.

The data depends only on the date it's built for. Seeding twice on the same day gives the same entries.

## App store review account

Reviewers at Apple and Google sign in with a demo account. Create or refresh it, on production too:

```bash
php artisan kippan:review-account
```

It signs in as `demo@lnidigital.com` / `password` (change them with `--email=` and `--password=`), has two-factor turned off, and owns a "Demo household" with about three months of entries ending today, budgets, recurring bills, card perks and an open question. A partner, Jamie (`jamie.demo@example.com`, who cannot sign in), shares it. Each run rebuilds only that household, and removes anyone a reviewer invited, so run it again before each submission to bring the dates up to today. Nothing else is touched.

## Common commands

| Command | What it does |
|---|---|
| `composer dev` | Starts the local development processes, including the Vite dev server, in one terminal. |
| `composer test` | Checks formatting, runs static analysis, then runs the test suite. CI runs the same steps. |
| `php artisan test` | Runs just the tests. |
| `composer lint` | Formats the code with Pint. |
| `composer types:check` | Runs static analysis with Larastan. |
| `npm run build` | Builds the front end for production. |

## How it fits together

- **`app/Tallora/`** holds the ledger engine: budget periods, budgets, goals, safe to spend, balance projections, bank CSV import and recurring-charge detection. It's a PHP port of the phone app's Dart engine and must give the same numbers.
- **`app/Actions/Tallora/`** holds every write, such as saving an entry, a transfer, a budget or a rule, or restoring a backup. The API and the web pages share these actions, so both apply the same rules.
- **`resources/views/pages/`** holds the web pages, as Livewire single-file components.
- **`routes/api.php`** holds the phone app's API, under `/api/v1`.
- **`database/seeders/`** holds the admin login (`DatabaseSeeder`) and the test data (`TestLedgerSeeder`).

### Keeping the web and the app in step

The phone app's engine is the reference implementation. `tests/Fixtures/cashflow_parity.json` holds its results for a set of scenarios, and `tests/Unit/Tallora/CashflowParityTest.php` checks that the PHP engine matches every figure.

When the app's calculations change:

1. regenerate the fixture from the app project with `tools/sync_parity_fixture.sh`, which also copies it into this repository;
2. run `php artisan test` here;
3. fix the PHP engine until the parity test passes.

## Deploying

Pushing to `main` deploys to Laravel Cloud. Make sure that:

- migrations run on deploy (`php artisan migrate --force`);
- `APP_NAME=Kippan` and `APP_URL=https://kippan.com` are set in the Cloud environment;
- the seeders are never run there. They refuse to in production anyway.
