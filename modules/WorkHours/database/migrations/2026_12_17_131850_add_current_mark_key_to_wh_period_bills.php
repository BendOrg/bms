<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A period has at most one current billing mark (#330). A mark is withdrawn with a reason and the
 * period may be marked again, so period_start alone cannot be unique: the key is on a generated
 * column that holds the period's start while the mark is current and NULL once it is withdrawn,
 * and NULLs never clash. Two clicks on "Mark billed" at the same moment can no longer both get in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wh_period_bills', function (Blueprint $table) {
            $table->date('current_period_start')->nullable()
                ->storedAs('IF(withdrawn_at IS NULL, period_start, NULL)')
                ->after('period_end');
            $table->unique('current_period_start', 'wh_period_bills_current_period_start_unique');
        });
    }

    public function down(): void
    {
        Schema::table('wh_period_bills', function (Blueprint $table) {
            $table->dropUnique('wh_period_bills_current_period_start_unique');
            $table->dropColumn('current_period_start');
        });
    }
};
