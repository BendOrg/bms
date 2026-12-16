<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Keeps the name and email of whoever made a change, as they were at the time. People change
 * their names, and the trail must still say who acted under the name others knew them by.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->string('actor_name', 201)->nullable()->after('user_id');
            $table->string('actor_email', 255)->nullable()->after('actor_name');
        });
    }

    public function down(): void
    {
        // The audit trail is append-only: rolling this back would drop it (#167). Rebuild a local
        // database with migrate:fresh instead.
        throw new LogicException('The audit trail is never rolled back.');
    }
};
