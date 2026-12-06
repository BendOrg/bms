<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('occupancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('household_id')->constrained('households');
            $table->enum('role', ['owner', 'tenant', 'family', 'visitor', 'house_sitter', 'other']);
            $table->date('moved_in');
            // The first day the person no longer lives there.
            $table->date('moved_out')->nullable();
            $table->date('expected_until')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['contact_id', 'moved_in']);
            $table->index(['household_id', 'moved_in']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('occupancies');
    }
};
