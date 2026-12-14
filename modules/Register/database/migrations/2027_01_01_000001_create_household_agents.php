<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // The managing agent of a household's tenancy, as a dated record: the agent in force on a day is the
        // latest unwithdrawn record that applies from that day or earlier. A null agent means none from that date.
        Schema::create('household_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households');
            $table->string('agent', 500)->nullable();
            $table->date('applies_from');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['household_id', 'applies_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('household_agents');
    }
};
