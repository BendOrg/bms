<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The audit trail. Rows are only ever inserted (see AuditEntry); each row's
 * fingerprint covers its content and the fingerprint of the row before it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seq')->unique();
            $table->dateTime('happened_at');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('ip', 45)->nullable();
            $table->string('module', 40);
            $table->string('action', 40);
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('summary', 255);
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->char('prev_hash', 64);
            $table->char('row_hash', 64);

            $table->index(['subject_type', 'subject_id']);
            $table->index(['module', 'happened_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_entries');
    }
};
