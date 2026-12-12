<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per work-hours period, minted when it starts with the Work Contributions Policy
 * version in force then. A period is never changed or withdrawn, and minting is not done by
 * a person, so there is no author or withdrawal column.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_periods', function (Blueprint $table) {
            $table->id();
            $table->date('starts_on')->unique();
            $table->date('ends_on');
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_periods');
    }
};
