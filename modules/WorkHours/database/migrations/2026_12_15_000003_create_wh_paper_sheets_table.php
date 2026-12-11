<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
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
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_paper_sheets');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
