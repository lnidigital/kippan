<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * The ledger. amount_cents is signed in the direction money moved for the
     * account, so an account balance is opening_cents plus a plain sum.
     */
    public function up(): void
    {
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_id', 64);
            // A calendar day, never an instant.
            $table->date('date');
            // Accounts are archived, not deleted, so history is never lost with one.
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            // Negative means money left the account.
            $table->bigInteger('amount_cents');
            // expense, income, transfer.
            $table->string('kind', 16);
            // Null for transfers. Deleting a category leaves its entries uncategorized.
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->text('note')->nullable();
            // Shared by the two mirrored rows of one transfer, e.g. "xfer-…".
            $table->string('transfer_id', 64)->nullable();
            // Rows seeded from the app's sample data; excluded from the free-plan limit.
            $table->boolean('is_sample')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
            $table->index(['user_id', 'date']);
            $table->index(['user_id', 'transfer_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transactions');
    }
};
