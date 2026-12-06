<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('change_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            // What the resident asked to have corrected; today only where_i_live.
            $table->string('field', 50);
            $table->string('current_value', 255)->nullable();
            $table->string('requested_value', 255);
            $table->date('done_on')->nullable();
            $table->unsignedBigInteger('done_by')->nullable();
            $table->string('done_note', 1000)->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index('done_on');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('change_requests');
    }
};
