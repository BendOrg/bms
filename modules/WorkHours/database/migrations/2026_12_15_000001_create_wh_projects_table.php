<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups');
            $table->string('name', 120);
            $table->string('budget_line_ref', 60)->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();

            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_projects');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
