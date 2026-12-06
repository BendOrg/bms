<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Public holidays are no longer kept (#68): pay-by dates count calendar days.
 * The table is dropped only while it is empty, because records are never
 * deleted; a table that holds lines stays for someone to look at first.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('public_holidays')) {
            return;
        }
        if (DB::table('public_holidays')->exists()) {
            fwrite(STDERR, "public_holidays still holds lines, so it was left in place. Check them, then drop the table by hand.\n");

            return;
        }
        Schema::drop('public_holidays');
    }

    public function down(): void
    {
        if (Schema::hasTable('public_holidays')) {
            return;
        }
        Schema::create('public_holidays', function (Blueprint $table) {
            $table->id();
            $table->date('holiday_date');
            $table->string('name', 80);
            $table->string('note', 160)->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index('holiday_date');
        });
    }
};
