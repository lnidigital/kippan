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

    /** @var list<array{0: string, 1: int, 2: bool}> Name, colour, income. */
    public const CATEGORIES = [
        ['Groceries', 4, false],
        ['Eating out', 3, false],
        ['Transport', 6, false],
        ['Home', 0, false],
        ['Health', 5, false],
        ['Fun', 1, false],
        ['Shopping', 2, false],
        ['Rent', 7, false],
        ['Bills', 9, false],
        ['Salary', 11, true],
        ['Freelance', 10, true],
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
        foreach (self::CATEGORIES as [$name, $hue, $income]) {
            (new UpsertCategory)->handle($user, ClientId::next('cat'), ['name' => $name, 'hueIndex' => $hue, 'isIncome' => $income]);
        }
    }
}
