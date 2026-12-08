<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One row per bank file imported: what was in it, and the file itself,
     * kept in the database because the app server's disk does not survive a
     * deploy.
     */
    public function up(): void
    {
        Schema::create('import_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('account_client_id');
            $table->string('account_name');
            $table->string('filename');
            $table->string('bank')->nullable();
            $table->unsignedInteger('row_count');
            $table->unsignedInteger('imported_count');
            $table->date('first_date')->nullable();
            $table->date('last_date')->nullable();
            $table->unsignedInteger('size');
            // gzip, then base64: safe in any text column on any database.
            $table->longText('contents');
            $table->timestamps();

            $table->index(['organization_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_batches');
    }
};
