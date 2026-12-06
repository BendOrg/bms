<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('worker_contact_id')->constrained('contacts');
            $table->foreignId('credit_contact_id')->constrained('contacts');
            $table->foreignId('task_id')->constrained('wh_tasks');
            $table->date('work_date');
            $table->decimal('hours', 5, 2);
            $table->string('note', 255)->nullable();
            $table->unsignedBigInteger('entered_by');
            $table->date('count_in_period')->nullable();
            $table->foreignId('paper_sheet_id')->nullable()->constrained('wh_paper_sheets');
            $table->unsignedBigInteger('double_confirmed_by')->nullable();
            $table->unsignedBigInteger('double_kept_by')->nullable();
            $table->dateTime('double_kept_at')->nullable();

            $table->index(['credit_contact_id', 'work_date']);
            $table->index(['work_date', 'task_id']);

            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_entries');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
