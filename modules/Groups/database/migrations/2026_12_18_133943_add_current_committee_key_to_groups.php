<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * There is one Coordination Committee, the root of the tree (#366). Nothing above it can be locked before
 * the check, so the database holds the rule: the key is 1 while a committee is current and null otherwise,
 * and a second current committee breaks the unique key. MariaDB allows many nulls.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->unsignedTinyInteger('current_committee_key')->nullable()
                ->storedAs("CASE WHEN kind = 'committee' AND withdrawn_at IS NULL THEN 1 ELSE NULL END")
                ->unique();
        });
    }

    public function down(): void
    {
        Schema::table('groups', function (Blueprint $table) {
            $table->dropUnique(['current_committee_key']);
            $table->dropColumn('current_committee_key');
        });
    }
};
