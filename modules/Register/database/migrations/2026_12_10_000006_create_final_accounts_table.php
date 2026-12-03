<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('final_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('occupancy_id')->constrained('occupancies');
            $table->date('raised_on');
            $table->date('done_on')->nullable();
            $table->unsignedBigInteger('done_by')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('final_accounts');
    }
};
