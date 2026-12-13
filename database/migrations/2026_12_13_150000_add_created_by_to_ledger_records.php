<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who added each entry, recurring payment and card perk, so comments on it
 * can tell them. Existing rows go to the organization's owner.
 */
return new class extends Migration
{
    private const TABLES = ['transactions', 'bill_rules', 'card_perks'];

    public function up(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('created_by')->nullable()->after('organization_id')->constrained('users')->nullOnDelete();
            });
        }

        foreach (DB::table('organization_user')->where('role', 'owner')->get(['organization_id', 'user_id']) as $owner) {
            foreach (self::TABLES as $name) {
                DB::table($name)->where('organization_id', $owner->organization_id)->whereNull('created_by')->update(['created_by' => $owner->user_id]);
            }
        }
    }

    public function down(): void
    {
        foreach (self::TABLES as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('created_by');
            });
        }
    }
};
