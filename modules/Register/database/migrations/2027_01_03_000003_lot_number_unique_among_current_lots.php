<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // A lot added by mistake is withdrawn (#186) and must not keep its number from the right lot, so the
        // number is unique among current lots only. The application checks it; the index stays for look-ups.
        Schema::table('lots', function (Blueprint $table) {
            $table->dropUnique(['lot_no']);
            $table->index('lot_no');
        });
    }

    public function down(): void
    {
        Schema::table('lots', function (Blueprint $table) {
            $table->dropIndex(['lot_no']);
            $table->unique('lot_no');
        });
    }
};
