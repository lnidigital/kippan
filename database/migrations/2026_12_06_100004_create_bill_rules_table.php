<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * A bill rule is a repeating commitment (rent, salary, a subscription). It is
     * expanded into dates on demand and never written into transactions.
     */
    public function up(): void
    {
        Schema::create('bill_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_id', 64);
            $table->string('name');
            // Signed like a transaction: negative for a bill, positive for income.
            $table->bigInteger('amount_cents');
            // Accounts are archived, not deleted, so a rule keeps its account.
            $table->foreignId('account_id')->constrained()->restrictOnDelete();
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            // weekly, monthly, yearly.
            $table->string('cadence', 16);
            // Weekday 1–7 for weekly, day of month 1–31 otherwise (clamped in short months).
            $table->unsignedTinyInteger('anchor_day');
            // Month 1–12, used by yearly rules only.
            $table->unsignedTinyInteger('anchor_month')->default(1);
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->boolean('paused')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('bill_rules');
    }
};
