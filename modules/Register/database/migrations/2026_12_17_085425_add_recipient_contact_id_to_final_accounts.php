<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A final account keeps who received the household's bills when it was raised (#191): the resident
 * ticked "receives household bills" just before the move-out. The tick moves on with the move, so the
 * account never reads it back. Accounts raised before this have none, and none is worked out for them
 * from today's ticks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('final_accounts', function (Blueprint $table) {
            $table->foreignId('recipient_contact_id')->nullable()->after('occupancy_id')->constrained('contacts');
        });
    }

    public function down(): void
    {
        Schema::table('final_accounts', function (Blueprint $table) {
            $table->dropConstrainedForeignId('recipient_contact_id');
        });
    }
};
