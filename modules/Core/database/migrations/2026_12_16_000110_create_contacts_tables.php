<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Contacts: every person and organisation BMS knows, and the log-ins among them, with Laravel's
 * password-reset and session tables.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('contacts') && DB::table(config('database.migrations.table'))->where('migration', '0001_01_01_000000_create_users_table')->exists()) {
            return;
        }

        Schema::create('contacts', function (Blueprint $table) {
            $table->id();
            // Null once a removed person's names are wiped; the list shows "Removed person 123" instead.
            $table->string('first_name', 100)->nullable();
            $table->string('last_name', 100)->nullable();
            $table->string('organisation_name', 120)->nullable();
            // Not unique: contacts without a log-in may share an email. login_email below keeps log-ins apart.
            $table->string('email')->nullable()->index();
            $table->string('password')->nullable();
            $table->string('address', 500)->nullable();
            // Where Bend sends formal notices (the NA Roll, #94). Without one the roll shows the postal address.
            $table->string('address_for_service', 500)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('mobile', 50)->nullable();
            $table->dateTime('details_confirmed_at')->nullable();
            $table->text('notes')->nullable();
            // The log-in kind: none, user, system_admin or leaving_user.
            $table->string('login', 20)->default('none');
            $table->boolean('active')->default(true);
            // The day they stopped being connected to Bend; set by the nightly leavers job.
            $table->date('left_on')->nullable();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason')->nullable();
            // A removed person keeps the row, with when and by which request (#76).
            $table->dateTime('removed_at')->nullable();
            $table->unsignedBigInteger('removal_request_id')->nullable();
            // The email of a log-in (any kind but none, not withdrawn), else null. Its unique index lets
            // no two log-ins share an email, while contacts without a log-in may. MariaDB allows many nulls.
            $table->string('login_email')->nullable()
                ->storedAs("CASE WHEN login <> 'none' AND withdrawn_at IS NULL THEN email ELSE NULL END")
                ->unique();
            $table->dateTime('invited_at')->nullable();
            $table->dateTime('password_set_at')->nullable();
            $table->rememberToken();
            $table->timestamps();

            $table->index(['last_name', 'first_name']);
        });

        Schema::create('password_reset_tokens', function (Blueprint $table) {
            $table->string('email')->primary();
            $table->string('token');
            $table->timestamp('created_at')->nullable();
        });

        Schema::create('sessions', function (Blueprint $table) {
            $table->string('id')->primary();
            $table->foreignId('user_id')->nullable()->index();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->longText('payload');
            $table->integer('last_activity')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sessions');
        Schema::dropIfExists('password_reset_tokens');
        Schema::dropIfExists('contacts');
    }
};
