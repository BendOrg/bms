<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two-step log-in (#112). The secret is stored encrypted (the model casts it). Rows are withdrawn with a
 * reason, never deleted; only last_used_step and used_at are ever written in place.
 */
return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('two_step_recovery_codes');
        Schema::dropIfExists('two_step_logins');
    }

    private function withdrawn(Blueprint $table): void
    {
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
