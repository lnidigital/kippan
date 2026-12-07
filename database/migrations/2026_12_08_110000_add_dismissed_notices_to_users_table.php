<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Hints the user closed, by name, so they stay closed.
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->json('dismissed_notices')->nullable()->after('timezone');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('dismissed_notices');
        });
    }
};
