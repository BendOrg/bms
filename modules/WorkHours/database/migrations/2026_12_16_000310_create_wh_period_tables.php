<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * One row per work-hours period, minted when it starts with the Work Contributions Policy version in
 * force then. A period is never changed or withdrawn, and minting is not done by a person, so there is
 * no author or withdrawal column.
 *
 * A period marked billed (#202): the shortfall lines and totals as they were when the invoices were
 * entered. While the mark is current the period's figures cannot change; it is withdrawn with a reason,
 * never changed. The lines are written once with the mark and never changed.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('wh_periods') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_26_000001_create_wh_periods_table')->exists()) {
            return;
        }

        Schema::create('wh_periods', function (Blueprint $table) {
            $table->id();
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->timestamps();
        });

        Schema::create('wh_period_bills', function (Blueprint $table) {
            $table->id();
            $table->date('period_start')->index();
            $table->date('period_end');
            $table->decimal('hours', 10, 2);
            $table->decimal('amount', 12, 2);
            $table->foreignId('billed_by')->constrained('contacts');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();
        });

        Schema::create('wh_period_bill_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('period_bill_id')->constrained('wh_period_bills');
            $table->unsignedInteger('line_no');
            $table->string('payer', 255);
            $table->string('lot_no', 20);
            $table->decimal('hours', 10, 2);
            $table->decimal('amount', 12, 2);
            $table->string('description', 1000);
            $table->string('currency', 80);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_period_bill_lines');
        Schema::dropIfExists('wh_period_bills');
        Schema::dropIfExists('wh_periods');
    }
};
