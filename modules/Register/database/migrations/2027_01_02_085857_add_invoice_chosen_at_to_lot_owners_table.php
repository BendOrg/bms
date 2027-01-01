<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** When a person chose this owner to receive the lot's invoices (#475); null while BMS only passed the tick on by itself. */
    public function up(): void
    {
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->timestamp('invoice_chosen_at')->nullable()->after('receives_invoice');
        });
    }

    public function down(): void
    {
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->dropColumn('invoice_chosen_at');
        });
    }
};
