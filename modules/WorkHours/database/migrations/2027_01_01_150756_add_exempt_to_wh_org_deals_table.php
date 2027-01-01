<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** An organisation may be exempt from paying for work hours, from a date (#451). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wh_org_deals', function (Blueprint $table) {
            $table->boolean('exempt')->default(false)->after('pools');
        });
    }

    public function down(): void
    {
        Schema::table('wh_org_deals', function (Blueprint $table) {
            $table->dropColumn('exempt');
        });
    }
};
