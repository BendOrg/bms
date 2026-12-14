<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('owner_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->foreignId('owner_contact_id')->constrained('contacts');
            $table->string('kind', 20);
            $table->foreignId('occupancy_id')->nullable()->constrained('occupancies');
            $table->foreignId('contact_id')->nullable()->constrained('contacts');
            $table->foreignId('checked_by')->nullable()->constrained('contacts');
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();

            $table->index(['owner_contact_id', 'kind', 'created_at'], 'owner_changes_lookups');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_changes');
    }
};
