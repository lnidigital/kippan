<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An envelope with a target is a goal: money set aside each period for later.
     */
    public function up(): void
    {
        Schema::table('envelopes', function (Blueprint $table) {
            $table->unsignedBigInteger('target_cents')->nullable()->after('rollover');
            $table->date('target_date')->nullable()->after('target_cents');
            $table->date('starts_on')->nullable()->after('target_date');
        });
    }

    public function down(): void
    {
        Schema::table('envelopes', function (Blueprint $table) {
            $table->dropColumn(['target_cents', 'target_date', 'starts_on']);
        });
    }
};
