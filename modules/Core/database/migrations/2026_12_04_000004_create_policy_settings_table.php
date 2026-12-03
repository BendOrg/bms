<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_settings', function (Blueprint $table) {
            $table->id();
            $table->string('setting_key', 60);
            $table->string('value', 255)->default('');
            $table->date('effective_from');
            $table->string('decision_ref', 255);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['setting_key', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_settings');
    }
};
