<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the bank's CSV said about an imported entry, kept beside Kippan's own
 * fields. All optional: entries added by hand have none of it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->text('bank_description')->nullable();
            $table->string('bank_reference', 191)->nullable();
            $table->date('posted_on')->nullable();
            $table->string('check_number', 32)->nullable();
            $table->string('bank_category', 120)->nullable();
            $table->string('payment_type', 60)->nullable();
            $table->decimal('foreign_amount', 15, 4)->nullable();
            $table->string('foreign_currency', 10)->nullable();
            $table->bigInteger('balance_cents')->nullable();
            $table->string('location')->nullable();

            $table->index(['account_id', 'bank_reference']);
        });
    }

    public function down(): void
    {
        Schema::table('transactions', function (Blueprint $table) {
            $table->dropIndex(['account_id', 'bank_reference']);
            $table->dropColumn(['bank_description', 'bank_reference', 'posted_on', 'check_number', 'bank_category',
                'payment_type', 'foreign_amount', 'foreign_currency', 'balance_cents', 'location']);
        });
    }
};
