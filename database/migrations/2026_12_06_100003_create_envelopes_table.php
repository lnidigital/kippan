<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * An envelope holds a category's allowance per budget period, not a balance:
     * what has been spent is always computed from transactions.
     */
    public function up(): void
    {
        Schema::create('envelopes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('client_id', 64);
            // One envelope per category; deleting the category takes its envelope with it.
            $table->foreignId('category_id')->unique()->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('budget_cents');
            // Carries both leftovers and overspend into the next period.
            $table->boolean('rollover')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('envelopes');
    }
};
