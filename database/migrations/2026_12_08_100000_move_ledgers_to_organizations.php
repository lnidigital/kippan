<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Tables that hold a ledger, with the unique keys and indexes that
     * included the owner.
     *
     * @var array<string, array{unique: list<list<string>>, index: list<list<string>>}>
     */
    private const LEDGER_TABLES = [
        'accounts' => ['unique' => [['client_id']], 'index' => []],
        'categories' => ['unique' => [['client_id']], 'index' => []],
        'envelopes' => ['unique' => [['client_id']], 'index' => []],
        'bill_rules' => ['unique' => [['client_id']], 'index' => []],
        'transactions' => ['unique' => [['client_id']], 'index' => [['date'], ['transfer_id']]],
        'import_layouts' => ['unique' => [['signature']], 'index' => []],
        'recurring_dismissals' => ['unique' => [['key']], 'index' => []],
        'deleted_imports' => ['unique' => [['key']], 'index' => []],
    ];

    /**
     * A ledger belongs to an organization instead of a user, so it can be
     * shared, and one person can keep several. Each existing user gets an
     * organization called Personal holding what they had.
     */
    public function up(): void
    {
        Schema::create('organizations', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('currency_symbol', 8)->default('$');
            $table->unsignedTinyInteger('period_start_day')->default(1);
            $table->timestamps();
        });

        Schema::create('organization_user', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('role', 16);
            $table->timestamps();

            $table->unique(['organization_id', 'user_id']);
        });

        Schema::create('organization_invitations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->string('email');
            $table->string('token', 64)->unique();
            $table->foreignId('invited_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['organization_id', 'email']);
        });

        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('current_organization_id')->nullable()->after('timezone')->constrained('organizations')->nullOnDelete();
        });

        foreach (array_keys(self::LEDGER_TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('organization_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
        }

        // Everyone's own ledger becomes their Personal organization.
        foreach (DB::table('users')->orderBy('id')->get() as $user) {
            $now = now();
            $organization = DB::table('organizations')->insertGetId([
                'name' => 'Personal',
                'currency_symbol' => $user->currency_symbol ?? '$',
                'period_start_day' => $user->period_start_day ?? 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);

            DB::table('organization_user')->insert(['organization_id' => $organization, 'user_id' => $user->id, 'role' => 'owner', 'created_at' => $now, 'updated_at' => $now]);
            DB::table('users')->where('id', $user->id)->update(['current_organization_id' => $organization]);

            foreach (array_keys(self::LEDGER_TABLES) as $name) {
                DB::table($name)->where('user_id', $user->id)->update(['organization_id' => $organization]);
            }
        }

        foreach (self::LEDGER_TABLES as $name => $keys) {
            Schema::table($name, function (Blueprint $table) use ($keys) {
                // The foreign key first: MySQL may be using the unique index for it.
                $table->dropForeign(['user_id']);

                foreach ($keys['unique'] as $columns) {
                    $table->dropUnique(['user_id', ...$columns]);
                }

                foreach ($keys['index'] as $columns) {
                    $table->dropIndex(['user_id', ...$columns]);
                }
            });

            Schema::table($name, function (Blueprint $table) use ($keys) {
                $table->dropColumn('user_id');
                $table->foreignId('organization_id')->nullable(false)->change();

                foreach ($keys['unique'] as $columns) {
                    $table->unique(['organization_id', ...$columns]);
                }

                foreach ($keys['index'] as $columns) {
                    $table->index(['organization_id', ...$columns]);
                }
            });
        }

        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('users', function (Blueprint $table) {
                $table->dropColumn(['currency_symbol', 'period_start_day']);
            });
        });
    }

    /**
     * Back to one ledger per user: each organization's data goes to its
     * owner. Members lose access, and a user who owned several
     * organizations would end up with them merged, so this is refused then.
     */
    public function down(): void
    {
        $owners = DB::table('organization_user')->where('role', 'owner')->get(['organization_id', 'user_id']);

        if ($owners->groupBy('user_id')->contains(fn ($rows) => $rows->count() > 1)) {
            throw new RuntimeException('Someone owns more than one organization; their ledgers cannot be put back into one.');
        }

        Schema::table('users', function (Blueprint $table) {
            $table->string('currency_symbol', 8)->default('$');
            $table->unsignedTinyInteger('period_start_day')->default(1);
        });

        foreach (array_keys(self::LEDGER_TABLES) as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('user_id')->nullable()->after('id')->constrained()->cascadeOnDelete();
            });
        }

        foreach ($owners as $owner) {
            $organization = DB::table('organizations')->where('id', $owner->organization_id);
            DB::table('users')->where('id', $owner->user_id)->update([
                'currency_symbol' => $organization->value('currency_symbol'),
                'period_start_day' => $organization->value('period_start_day'),
            ]);

            foreach (array_keys(self::LEDGER_TABLES) as $name) {
                DB::table($name)->where('organization_id', $owner->organization_id)->update(['user_id' => $owner->user_id]);
            }
        }

        foreach (self::LEDGER_TABLES as $name => $keys) {
            Schema::table($name, function (Blueprint $table) use ($keys) {
                $table->dropForeign(['organization_id']);

                foreach ($keys['unique'] as $columns) {
                    $table->dropUnique(['organization_id', ...$columns]);
                }

                foreach ($keys['index'] as $columns) {
                    $table->dropIndex(['organization_id', ...$columns]);
                }
            });

            Schema::table($name, function (Blueprint $table) use ($keys) {
                $table->dropColumn('organization_id');
                $table->foreignId('user_id')->nullable(false)->change();

                foreach ($keys['unique'] as $columns) {
                    $table->unique(['user_id', ...$columns]);
                }

                foreach ($keys['index'] as $columns) {
                    $table->index(['user_id', ...$columns]);
                }
            });
        }

        // SQLite rebuilds the users table to drop a foreign key; with checks on,
        // that would delete every row pointing at a user.
        Schema::withoutForeignKeyConstraints(function () {
            Schema::table('users', function (Blueprint $table) {
                $table->dropForeign(['current_organization_id']);
                $table->dropColumn('current_organization_id');
            });
        });

        Schema::dropIfExists('organization_invitations');
        Schema::dropIfExists('organization_user');
        Schema::dropIfExists('organizations');
    }
};
