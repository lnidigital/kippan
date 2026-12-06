<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A display symbol only: Tallora holds one currency per user and no exchange rates.
            $table->string('currency_symbol', 8)->default('$')->after('password');
            // Day of the month a budget period starts on, 1–28.
            $table->unsignedTinyInteger('period_start_day')->default(1)->after('currency_symbol');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['currency_symbol', 'period_start_day']);
        });
    }
};
