<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /** The expected end the lot's owners were reminded about (#452): a stay whose expected end moves is reminded again. */
    public function up(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->date('end_reminded_for')->nullable()->after('expected_until');
        });
    }

    public function down(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->dropColumn('end_reminded_for');
        });
    }
};
