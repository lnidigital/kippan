<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for what pages look rows up by: an entry's comments, attachments
 * and tags, a perk's comments, and a person's organizations. Skipped where
 * the database already made one for the foreign key.
 */
return new class extends Migration
{
    private const INDEXES = [
        'transaction_comments' => ['transaction_id'],
        'transaction_attachments' => ['transaction_id'],
        'card_perk_comments' => ['card_perk_id'],
        'tag_transaction' => ['transaction_id'],
        'organization_user' => ['user_id'],
    ];

    public function up(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            if (! Schema::hasIndex($table, $columns)) {
                Schema::table($table, fn (Blueprint $t) => $t->index($columns, $this->name($table, $columns)));
            }
        }
    }

    public function down(): void
    {
        foreach (self::INDEXES as $table => $columns) {
            if (Schema::hasIndex($table, $this->name($table, $columns))) {
                Schema::table($table, fn (Blueprint $t) => $t->dropIndex($this->name($table, $columns)));
            }
        }
    }

    /** @param  list<string>  $columns */
    private function name(string $table, array $columns): string
    {
        return $table.'_'.implode('_', $columns).'_speed_index';
    }
};
