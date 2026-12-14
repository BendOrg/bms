<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The business an owner or a landlord uses to receive notices for them: name and address, free text.
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->string('agent', 500)->nullable();
        });
        Schema::table('occupancies', function (Blueprint $table) {
            $table->string('managing_agent', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('lot_owners', function (Blueprint $table) {
            $table->dropColumn('agent');
        });
        Schema::table('occupancies', function (Blueprint $table) {
            $table->dropColumn('managing_agent');
        });
    }
};
