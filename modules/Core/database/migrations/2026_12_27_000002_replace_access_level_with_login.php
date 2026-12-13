<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ten access levels give way to access groups and a log-in kind (none, user, system_admin,
 * leaving_user). Production has no data yet, so no level is carried over: every contact starts
 * without a log-in. login_email is made again from the new column, as it was from the old one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropUnique(['login_email']);
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('login_email');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('access_level');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('login', 20)->default('none')->after('notes');
        });
        Schema::table('contacts', function (Blueprint $table) {
            // The email of a log-in (any kind but none, not withdrawn), else null. Its unique index lets
            // no two log-ins share an email, while contacts without a log-in may. MariaDB allows many nulls.
            $table->string('login_email')->nullable()->after('withdrawal_reason')
                ->storedAs("CASE WHEN login <> 'none' AND withdrawn_at IS NULL THEN email ELSE NULL END")
                ->unique();
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropUnique(['login_email']);
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('login_email');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('login');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('access_level', 20)->default('none')->after('notes');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('login_email')->nullable()->after('withdrawal_reason')
                ->storedAs("CASE WHEN access_level <> 'none' AND withdrawn_at IS NULL THEN email ELSE NULL END")
                ->unique();
        });
    }
};
