<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The audit trail. Rows are only ever inserted (see AuditEntry); each row's
 * fingerprint covers its content and the fingerprint of the row before it.
 *
 * audit_head is one row (id 1) holding the last seq and fingerprint. Writers
 * lock it by primary key, so they queue on that row without gap locks.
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

        Schema::create('audit_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_seq');
            $table->char('last_hash', 64);
        });

        DB::table('audit_head')->insert(['id' => 1, 'last_seq' => 0, 'last_hash' => str_repeat('0', 64)]);
    }

    public function down(): void
    {
        // The audit trail is append-only: rolling this back would drop it (#167). Rebuild a local
        // database with migrate:fresh instead.
        throw new LogicException('The audit trail is never rolled back.');
    }
};
