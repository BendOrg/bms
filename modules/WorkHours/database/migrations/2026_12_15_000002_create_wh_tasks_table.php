<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('project_id')->constrained('wh_projects');
            $table->string('name', 160);
            $table->string('scope', 400)->nullable();
            $table->enum('status', ['listed', 'declined', 'closed'])->default('listed');
            $table->boolean('is_board')->default(false);
            $table->unsignedBigInteger('added_by');
            $table->unsignedBigInteger('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->unsignedBigInteger('declined_by')->nullable();
            $table->dateTime('declined_at')->nullable();
            $table->unsignedBigInteger('closed_by')->nullable();
            $table->dateTime('closed_at')->nullable();
            $table->string('note', 255)->nullable();

            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_tasks');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
