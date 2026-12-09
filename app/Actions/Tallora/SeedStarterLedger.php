<?php

namespace App\Actions\Tallora;

use App\Models\User;
use App\Tallora\ClientId;
use Illuminate\Support\Facades\DB;

/**
 * The accounts and categories a new user starts with, so the first entry
 * has somewhere to go. The same set the app has always offered.
 *
 * Only for a ledger with nothing in it: a user who deleted the starter
 * categories on purpose does not get them back.
 */
class SeedStarterLedger
{
    /** @var list<array{0: string, 1: string}> Name, kind. */
    public const ACCOUNTS = [
        ['Everyday', 'checking'],
        ['Cash', 'cash'],
    ];

    /** @var list<array{0: string, 1: int, 2: bool, 3: string}> Name, colour, income, description. */
    public const CATEGORIES = [
        ['Groceries', 4, false, 'Supermarket, farmers market and other food you cook at home.'],
        ['Eating out', 3, false, 'Restaurants, cafés, coffee, takeaway and food delivery.'],
        ['Transport', 6, false, 'Fuel, parking, tolls, buses and trains, taxis and rideshare, car repairs.'],
        ['Home', 0, false, 'Things for the house: furniture, repairs, cleaning and household supplies. Not rent or utilities.'],
        ['Health', 5, false, 'Doctor, dentist, pharmacy, prescriptions, glasses and the gym.'],
        ['Fun', 1, false, 'Hobbies, outings, movies, concerts, games and trips.'],
        ['Shopping', 2, false, 'Clothes, electronics, gifts and other personal purchases.'],
        ['Rent', 7, false, 'Rent or mortgage payment for where you live.'],
        ['Bills', 9, false, 'Regular household bills: electricity, water, gas, internet, phone, insurance and subscriptions.'],
        ['Salary', 11, true, 'Pay from your job.'],
        ['Freelance', 10, true, 'Income from side work, contracts and gigs.'],
    ];

    /**
     * @return bool Whether anything was added.
     */
    public function handle(User $user): bool
    {
        if ($user->accounts()->exists() || $user->categories()->exists() || $user->transactions()->exists()) {
            return false;
        }

        DB::transaction(function () use ($user) {
            foreach (self::ACCOUNTS as [$name, $kind]) {
                (new UpsertAccount)->handle($user, ClientId::next('acc'), ['name' => $name, 'kind' => $kind, 'openingCents' => 0]);
            }

            $this->categories($user);
        });

        return true;
    }

    /**
     * Just the starter categories, for a user who has accounts or entries
     * but no categories and asked for them.
     *
     * @return bool Whether anything was added: nothing is, once there is a category.
     */
    public function categoriesOnly(User $user): bool
    {
        return DB::transaction(function () use ($user) {
            if ($user->categories()->lockForUpdate()->exists()) {
                return false;
            }

            $this->categories($user);

            return true;
        });
    }

    private function categories(User $user): void
    {
        foreach (self::CATEGORIES as [$name, $hue, $income, $description]) {
            (new UpsertCategory)->handle($user, ClientId::next('cat'), ['name' => $name, 'hueIndex' => $hue, 'isIncome' => $income, 'description' => $description]);
        }
    }
}
