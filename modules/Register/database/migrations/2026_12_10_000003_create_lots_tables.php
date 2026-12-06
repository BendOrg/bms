<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('lots', function (Blueprint $table) {
            $table->id();
            $table->string('lot_no', 20)->unique();
            $table->string('street_no', 20);
            $table->decimal('unit_entitlement', 8, 2);
            $table->unsignedTinyInteger('households_count')->default(1);
            $table->text('notes')->nullable();
            $this->housekeeping($table);
        });

        Schema::create('lot_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->date('owned_from');
            $table->date('owned_to')->nullable();
            $this->housekeeping($table);

            $table->index(['lot_id', 'owned_from']);
        });

        Schema::create('households', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->string('label', 60);
            $table->boolean('pays_electricity')->default(true);
            $table->boolean('does_work_hours')->default(true);
            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('households');
        Schema::dropIfExists('lot_owners');
        Schema::dropIfExists('lots');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
