<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Removal requests (#76): a person's request to have their data removed, prepared by one officer and
 * confirmed by another. The request holds no name or other personal text. A removed contact keeps its
 * row, with removed_at and the request that removed it, and its names become null.
 *
 * Module switches (#75): rows are only added, and the newest row for a module decides its state.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('removal_requests') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_28_000002_create_removal_requests_table')->exists()) {
            return;
        }

        Schema::create('module_switches', function (Blueprint $table) {
            $table->id();
            $table->string('module', 40);
            $table->string('state', 3);
            $table->string('note', 200);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index('module');
        });

        Schema::create('removal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->dateTime('asked_at');
            $table->enum('asked_how', ['on_page', 'email', 'paper']);
            // The person, their carer, or an officer who recorded a request made by email or on paper.
            $table->unsignedBigInteger('asked_by');
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->dateTime('prepared_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->enum('status', ['asked', 'prepared', 'waiting', 'done', 'withdrawn'])->default('asked');
            $table->unsignedBigInteger('bills_settled_by')->nullable();
            $table->dateTime('bills_settled_at')->nullable();
            $table->string('bills_note', 500)->nullable();
            $table->dateTime('now_wiped_at')->nullable();
            $table->dateTime('rest_wiped_at')->nullable();
            $table->date('roll_until')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['contact_id', 'status']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('removal_requests');
        Schema::dropIfExists('module_switches');
    }
};
