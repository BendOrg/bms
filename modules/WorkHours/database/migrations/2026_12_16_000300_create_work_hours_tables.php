<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Work hours: projects and their tasks, the hours people enter (on the page or from a paper sheet),
 * exemptions, and the jobs board.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('wh_projects') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_15_000001_create_wh_projects_table')->exists()) {
            return;
        }

        Schema::create('wh_projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('group_id')->constrained('groups');
            $table->string('name', 120);
            $table->string('budget_line_ref', 60)->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();

            $this->housekeeping($table);
        });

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

        Schema::create('wh_paper_sheets', function (Blueprint $table) {
            $table->id();
            $table->string('ref', 20)->unique();
            $table->foreignId('contact_id')->nullable()->constrained('contacts');
            $table->date('received_date');
            $table->unsignedBigInteger('received_by');
            $table->decimal('hours_on_sheet', 6, 2)->nullable();
            $table->enum('status', ['to_enter', 'entered'])->default('to_enter');
            $table->unsignedBigInteger('checked_by')->nullable();
            $table->dateTime('checked_at')->nullable();
            $table->string('difference_reason', 255)->nullable();
            $table->string('scan_path')->nullable();

            $this->housekeeping($table);
        });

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

        Schema::create('wh_exemptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->decimal('share', 3, 2);
            $table->string('decision_ref', 80);

            $this->housekeeping($table);
        });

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
        Schema::dropIfExists('wh_exemptions');
        Schema::dropIfExists('wh_entries');
        Schema::dropIfExists('wh_paper_sheets');
        Schema::dropIfExists('wh_tasks');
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
