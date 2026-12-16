<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The result of the last check of the audit chain (#168): one row (id 1) with the last entry a check
 * found intact (the audit page checks only the entries after it) and when the whole chain was last
 * checked, with what result. It is derived from the trail and can be worked out again at any time, so
 * it is not itself audited; see ChainCheckpoint.
 *
 * audit_entries.user_id, which #168 also asks about, has its index already: the baseline migration
 * creates it, and take_over_older_schema adds it to an older database.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('audit_checkpoint', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('verified_seq')->nullable();
            $table->char('verified_hash', 64)->nullable();
            $table->dateTime('whole_checked_at')->nullable();
            $table->boolean('whole_intact')->nullable();
            $table->string('whole_result', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('audit_checkpoint');
    }
};
