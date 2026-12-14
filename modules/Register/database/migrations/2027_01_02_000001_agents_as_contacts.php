<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // An agent is an organisation contact, linked, in place of a line of free text (#105). Nothing is
        // copied: production holds no agents yet, and staging is seeded again.
        foreach (['lot_owners', 'household_agents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropColumn('agent');
            });
            Schema::table($name, function (Blueprint $table) {
                $table->foreignId('agent_contact_id')->nullable()->constrained('contacts');
            });
        }
    }

    public function down(): void
    {
        foreach (['lot_owners', 'household_agents'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->dropConstrainedForeignId('agent_contact_id');
            });
            Schema::table($name, function (Blueprint $table) {
                $table->string('agent', 500)->nullable();
            });
        }
    }
};
