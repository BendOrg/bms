<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A block on an address a removed person used loses its address (#76): the row stays, the address goes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('ip_blocks', function (Blueprint $table) {
            $table->string('ip_address', 45)->nullable()->change();
        });
    }

    public function down(): void
    {
        // Rows whose address was removed keep null; the column stays nullable.
    }
};
