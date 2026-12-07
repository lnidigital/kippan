<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * An entry someone has a question about ("needs a look"), and whether a
     * person wants an email when they are @mentioned in a comment.
     */
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->foreignId('needs_look_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('needs_look_at')->nullable();
            $table->index(['organization_id', 'needs_look_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('mention_emails')->default(true);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['organization_id', 'needs_look_at']);
            $table->dropForeign(['needs_look_by']);
            $table->dropColumn(['needs_look_by', 'needs_look_at']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('mention_emails');
        });
    }
};
