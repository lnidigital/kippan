<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A card's perks: reward rates, statement credits and its annual fee.
     */
    public function up(): void
    {
        Schema::create('card_perks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // Ledger ids, like everything the app syncs; a perk whose card is
            // gone is ignored and cleared with the ledger.
            $table->string('account_client_id');
            $table->string('kind', 16); // reward | credit | fee
            $table->string('name');
            // reward: basis points (300 = 3%); null category = everything else
            $table->unsignedInteger('rate_bp')->nullable();
            $table->string('category_client_id')->nullable();
            // credit and fee
            $table->unsignedInteger('amount_cents')->nullable();
            $table->string('cadence', 16)->nullable(); // monthly | quarterly | semiannual | yearly
            $table->string('merchant')->nullable(); // credits: text the entry's note contains
            $table->unsignedTinyInteger('month')->nullable(); // fee: month it is charged
            $table->string('notes', 500)->nullable();
            $table->timestamps();

            $table->index(['organization_id', 'account_client_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('card_perks');
    }
};
