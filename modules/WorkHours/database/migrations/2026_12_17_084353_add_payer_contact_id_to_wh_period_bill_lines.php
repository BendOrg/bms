<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Each billed shortfall line keeps who received the bill when the period was marked billed (#191): the
 * contact, beside the payer's name the line kept already. The "receives bills" and "receives invoice"
 * ticks move on later, so a bill made is never read back from them. Lines billed before this have
 * none, and none is worked out for them from today's ticks.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wh_period_bill_lines', function (Blueprint $table) {
            $table->foreignId('payer_contact_id')->nullable()->after('payer')->constrained('contacts');
        });
    }

    public function down(): void
    {
        Schema::table('wh_period_bill_lines', function (Blueprint $table) {
            $table->dropConstrainedForeignId('payer_contact_id');
        });
    }
};
