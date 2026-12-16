<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The audit trail. Rows are only ever inserted (see AuditEntry); each row's fingerprint covers its
 * content and the fingerprint of the row before it (see AuditTrail).
 *
 * audit_head is one row (id 1) holding the last seq and fingerprint. Writers lock it by primary key,
 * so they queue on that row without gap locks.
 *
 * audit_personal holds the personal text of the entries, so it can be wiped when a person asks Bend to
 * remove their data. An entry holds a placeholder ({slot}) where the text was; its fingerprint covers
 * personal_digest, made from the rows' salted digests, never from the text. Wiping clears value and
 * salt and keeps the digest, so the chain still checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('audit_entries') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_04_000001_create_audit_entries_table')->exists()) {
            return;
        }

        Schema::create('audit_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('seq')->unique();
            $table->dateTime('happened_at');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->string('module', 40);
            $table->string('action', 40);
            $table->string('subject_type', 120)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->string('summary', 255);
            $table->json('before_values')->nullable();
            $table->json('after_values')->nullable();
            $table->char('personal_digest', 64)->nullable();
            $table->char('prev_hash', 64);
            $table->char('row_hash', 64);

            $table->index(['subject_type', 'subject_id']);
            $table->index(['module', 'happened_at']);
            $table->index('user_id');
        });

        Schema::create('audit_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('last_seq');
            $table->char('last_hash', 64);
        });

        DB::table('audit_head')->insert(['id' => 1, 'last_seq' => 0, 'last_hash' => str_repeat('0', 64)]);

        Schema::create('audit_personal', function (Blueprint $table) {
            $table->id();
            $table->foreignId('audit_entry_id')->constrained('audit_entries');
            $table->string('slot', 40);
            // Whose text it is: wiping a person clears every row of theirs.
            $table->unsignedBigInteger('contact_id')->nullable()->index();
            $table->text('value')->nullable();
            $table->char('salt', 32)->nullable();
            $table->char('digest', 64);
            $table->dateTime('wiped_at')->nullable();

            $table->unique(['audit_entry_id', 'slot']);
        });
    }

    public function down(): void
    {
        // The audit trail is append-only: rolling this back would drop it (#167). Rebuild a local
        // database with migrate:fresh instead.
        throw new LogicException('The audit trail is never rolled back.');
    }
};
