<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_entry_questions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('entry_id')->constrained('wh_entries');
            $table->string('question', 400);
            $table->foreignId('asked_by')->constrained('contacts');
            $table->string('answer', 200)->nullable();
            $table->foreignId('answered_by')->nullable()->constrained('contacts');
            $table->dateTime('answered_at')->nullable();
            $table->foreignId('replacement_entry_id')->nullable()->constrained('wh_entries');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
            $table->string('withdrawal_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_entry_questions');
    }
};
