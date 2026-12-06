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
        Schema::create('import_layouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Identifies a bank's file by its header row (or its column count when it has none).
            $table->string('signature', 191);
            // A name for the layout, e.g. "Chase credit card".
            $table->string('name');
            // Which column holds what, the date format, and which way spending is signed.
            $table->json('layout');
            $table->timestamps();

            $table->unique(['user_id', 'signature']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('import_layouts');
    }
};
