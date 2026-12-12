<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "When the description starts with SQ *, file it under Eating out and tag
 * it #coffee": rules that categorize and tag entries, shared by everyone in
 * the organization.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('entry_rules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            // starts_with, contains, ends_with or is; never case-sensitive.
            $table->string('match', 20);
            $table->string('pattern', 100);
            $table->foreignId('account_id')->nullable()->constrained()->nullOnDelete();
            // any, out (spending) or in (income).
            $table->string('direction', 10)->default('any');
            $table->foreignId('category_id')->nullable()->constrained()->nullOnDelete();
            $table->json('tags')->nullable();
            $table->unsignedInteger('position')->default(0);
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['organization_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('entry_rules');
    }
};
