<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_board_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('task_id')->unique()->constrained('wh_tasks');
            $table->enum('state', ['open', 'taken', 'claimed', 'done', 'withdrawn']);
            $table->string('details', 1000)->nullable();
            $table->decimal('est_hours', 5, 2)->nullable();
            $table->date('needed_by')->nullable();
            $table->unsignedBigInteger('posted_by');
            $table->foreignId('taken_by_contact_id')->nullable()->constrained('contacts');
            $table->dateTime('taken_at')->nullable();
            $table->dateTime('claimed_at')->nullable();
            $table->foreignId('claim_entry_id')->nullable()->constrained('wh_entries');
            $table->string('claim_photo_path')->nullable();
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->string('check_note')->nullable();

            $this->housekeeping($table);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_board_jobs');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
