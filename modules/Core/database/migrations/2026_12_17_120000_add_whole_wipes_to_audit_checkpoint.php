<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What the last check of the whole chain found about personal text wiped without a confirmed removal
 * (#168). That list reads every owned slot, so only the check of the whole chain works it out, and the
 * audit page shows what it found instead of working it out on every view.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_checkpoint', function (Blueprint $table) {
            $table->text('whole_wipes')->nullable()->after('whole_result');
        });
    }

    public function down(): void
    {
        Schema::table('audit_checkpoint', function (Blueprint $table) {
            $table->dropColumn('whole_wipes');
        });
    }
};
