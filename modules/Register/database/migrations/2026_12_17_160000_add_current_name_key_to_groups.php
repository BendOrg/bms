<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * No two current groups side by side share a name (#193). A top-level group has no parent row to lock
 * before the check, so the database holds the rule: the key is the parent (0 for none) and the name
 * while the group is current, and null once it is withdrawn. MariaDB allows many nulls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->string('current_name_key', 170)->nullable()
                ->storedAs("CASE WHEN withdrawn_at IS NULL THEN CONCAT(COALESCE(parent_id, 0), '/', name) ELSE NULL END")
                ->unique();
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropUnique(['current_name_key']);
            $table->dropColumn('current_name_key');
        });
    }
};
