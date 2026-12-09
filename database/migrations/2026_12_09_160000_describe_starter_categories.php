<?php

use App\Actions\Tallora\SeedStarterLedger;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Gives the starter categories people already have the descriptions new ones
 * get. Only a category still named exactly as Kippan made it, of the same
 * kind, and with no description of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        foreach (SeedStarterLedger::CATEGORIES as [$name, , $income, $description]) {
            DB::table('categories')
                ->where('name', $name)
                ->where('is_income', $income)
                ->where(fn ($q) => $q->whereNull('description')->orWhere('description', ''))
                ->update(['description' => $description]);
        }
    }

    public function down(): void
    {
        foreach (SeedStarterLedger::CATEGORIES as [$name, , , $description]) {
            DB::table('categories')->where('name', $name)->where('description', $description)->update(['description' => null]);
        }
    }
};
