<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The household an owner's change was about, when it was about one (a managing agent).
        Schema::table('owner_changes', function (Blueprint $table) {
            $table->foreignId('household_id')->nullable()->constrained('households');
        });
    }

    public function down(): void
    {
        Schema::table('owner_changes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('household_id');
        });
    }
};
