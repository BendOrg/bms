<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The NA Roll lists an address for service for each person (#94), where Bend sends formal notices.
 * Optional: without one the roll shows the postal address.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->string('address_for_service', 500)->nullable()->after('address');
        });
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('address_for_service');
        });
    }
};
