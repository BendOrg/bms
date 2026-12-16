<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Personal text of the audit trail, kept beside the entries so it can be wiped when a person asks
 * Bend to remove their data. An entry holds a placeholder ({slot}) where the text was; its
 * fingerprint covers personal_digest, made from the rows' salted digests, never from the text.
 * Wiping clears value and salt and keeps the digest, so the chain still checks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->char('personal_digest', 64)->nullable()->after('after_values');
        });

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
