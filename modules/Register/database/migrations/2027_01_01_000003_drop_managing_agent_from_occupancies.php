<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

// The managing agent belongs to the household (household_agents), not to a stay.
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->dropColumn('managing_agent');
        });
    }

    public function down(): void
    {
        Schema::table('occupancies', function (Blueprint $table) {
            $table->string('managing_agent', 500)->nullable();
        });
    }
};
