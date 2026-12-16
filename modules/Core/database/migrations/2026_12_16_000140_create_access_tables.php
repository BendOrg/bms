<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Who may do what, and how a log-in is protected.
 *
 * Access groups (#88): named sets of ticked abilities, and the people in them. Ticks and memberships
 * are withdrawn with a reason, never deleted. granted_by and added_by are null when BMS itself did it.
 * A read-only group never changes anything (#158).
 *
 * Two-step log-in (#112). The secret is stored encrypted (the model casts it). Rows are withdrawn with a
 * reason, never deleted; only last_used_step and used_at are ever written in place.
 *
 * Addresses blocked from the log-in and password pages after too many failed log-ins (#78). A block ends
 * by itself at blocked_until; an officer who lifts it early withdraws it with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('access_groups') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_27_000001_create_access_groups_tables')->exists()) {
            return;
        }

        Schema::create('access_groups', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->text('description');
            $table->boolean('read_only')->default(false);
            $table->timestamps();
            $this->withdrawn($table);
        });

        Schema::create('access_group_abilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_group_id')->constrained('access_groups');
            $table->string('ability', 80);
            $table->foreignId('granted_by')->nullable()->constrained('contacts');
            $table->timestamps();
            $this->withdrawn($table);

            $table->index(['access_group_id', 'ability']);
        });

        Schema::create('access_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_group_id')->constrained('access_groups');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('added_by')->nullable()->constrained('contacts');
            $table->timestamps();
            $this->withdrawn($table);

            $table->index(['access_group_id', 'contact_id']);
            $table->index('contact_id');
        });

        Schema::create('two_step_logins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->text('secret');
            $table->dateTime('confirmed_at');
            $table->unsignedBigInteger('last_used_step')->nullable();
            $table->timestamps();
            $this->withdrawn($table);
        });

        Schema::create('two_step_recovery_codes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('two_step_login_id')->constrained('two_step_logins');
            $table->string('code_hash', 255);
            $table->dateTime('used_at')->nullable();
            $table->timestamps();
            $this->withdrawn($table);
        });

        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('ip_address', 45);
            $table->unsignedInteger('failures');
            $table->dateTime('blocked_until');
            $table->timestamps();
            $this->withdrawn($table);

            $table->index(['ip_address', 'blocked_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');
        Schema::dropIfExists('two_step_recovery_codes');
        Schema::dropIfExists('two_step_logins');
        Schema::dropIfExists('access_group_members');
        Schema::dropIfExists('access_group_abilities');
        Schema::dropIfExists('access_groups');
    }

    private function withdrawn(Blueprint $table): void
    {
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
