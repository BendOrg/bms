<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('kind', 10);
            $table->string('title', 80);
            $table->string('description', 1000)->default('');
            $table->string('signed_by', 20)->default('nobody');
            $table->string('module', 40)->nullable();
            $table->timestamps();
        });

        Schema::create('policy_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_id')->constrained('policies');
            $table->unsignedInteger('number');
            $table->string('status', 10);
            $table->date('adopted_on');
            $table->string('adopted_by', 120);
            $table->date('accepted_on')->nullable();
            $table->date('in_effect_from');
            $table->string('note', 500);
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->string('status_reason', 500)->nullable();
            $table->timestamps();

            $table->unique(['policy_id', 'number']);
            $table->index(['policy_id', 'status', 'in_effect_from']);
        });

        Schema::create('policy_version_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->string('setting_key', 60);
            $table->string('value', 255)->default('');
            $table->timestamps();

            $table->unique(['policy_version_id', 'setting_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_version_settings');
        Schema::dropIfExists('policy_versions');
        Schema::dropIfExists('policies');
    }
};
