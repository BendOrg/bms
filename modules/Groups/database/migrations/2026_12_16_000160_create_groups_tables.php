<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Bend's groups (focus groups, teams and committees) and their members, as the register created them until
 * they moved into a module of their own (#365, ruling in #363). A baseline: it builds both tables as a fresh
 * database had them before the move, the actor keys of add_foreign_keys_to_register_tables and the current
 * name key of the retired add_current_name_key_to_groups included.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built before the move has these already, from the register's migrations (#365).
        if (Schema::hasTable('groups') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_16_000200_create_register_tables')->exists()) {
            return;
        }

        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('groups');
            $table->enum('kind', ['focus_group', 'team', 'committee']);
            $table->string('name', 150);
            $this->housekeeping($table);
            // No two current groups side by side share a name (#193). A top-level group has no parent row to
            // lock before the check, so the database holds the rule: the key is the parent (0 for none) and
            // the name while the group is current, and null once it is withdrawn. MariaDB allows many nulls.
            $table->string('current_name_key', 170)->nullable()
                ->storedAs("CASE WHEN withdrawn_at IS NULL THEN CONCAT(COALESCE(parent_id, 0), '/', name) ELSE NULL END")
                ->unique();
        });

        Schema::create('group_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('group_id')->constrained('groups');
            $table->enum('group_role', ['member', 'convenor'])->default('member');
            // Before the housekeeping columns' key, so the indexes come in the order the register made them.
            $table->index(['contact_id', 'group_id']);
            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_memberships');
        Schema::dropIfExists('groups');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
