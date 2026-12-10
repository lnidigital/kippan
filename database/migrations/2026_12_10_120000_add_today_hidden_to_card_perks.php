<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A perk someone marked "Not interested": left off Today for everyone in
     * the organization, still listed on Perks.
     */
    public function up(): void
    {
        Schema::table('card_perks', function (Blueprint $table) {
            $table->timestamp('today_hidden_at')->nullable();
            $table->foreignId('today_hidden_by')->nullable()->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('card_perks', function (Blueprint $table) {
            $table->dropConstrainedForeignId('today_hidden_by');
            $table->dropColumn('today_hidden_at');
        });
    }
};
