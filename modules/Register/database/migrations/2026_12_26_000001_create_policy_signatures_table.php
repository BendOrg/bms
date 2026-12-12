<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policy_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('household_id')->nullable()->constrained('households');
            $table->date('signed_on');
            $table->unsignedBigInteger('recorded_by')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['policy_version_id', 'contact_id', 'household_id'], 'policy_signatures_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_signatures');
    }
};
