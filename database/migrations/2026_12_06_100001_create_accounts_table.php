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
        Schema::create('accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The id the app generated on the device, e.g. "acc-…".
            $table->string('client_id', 64);
            $table->string('name');
            // cash, checking, savings, card. Presentation only.
            $table->string('kind', 16);
            // Balance before the first transaction. Signed: a card may open negative.
            $table->bigInteger('opening_cents')->default(0);
            $table->boolean('archived')->default(false);
            $table->timestamps();

            $table->unique(['user_id', 'client_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('accounts');
    }
};
