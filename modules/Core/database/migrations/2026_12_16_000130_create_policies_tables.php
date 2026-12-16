<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Policies and their versions. A settings policy's version holds a value for every setting of the
 * policy; a document policy's version holds the adopted file.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('policies') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_26_000001_create_policies_tables')->exists()) {
            return;
        }

        Schema::create('policies', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('kind', 10);
            $table->string('title', 80);
            $table->string('description', 1000)->default('');
            // Who signs a document policy (nobody, residents, invoice recipients): text, not a contact.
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
            // Who adopted it (a meeting, a committee), typed as text: not a contact.
            $table->string('adopted_by', 120);
            $table->date('accepted_on')->nullable();
            $table->date('in_effect_from');
            $table->string('note', 500);
            $table->string('file_path')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->unsignedBigInteger('reviewed_by')->nullable();
            $table->string('status_reason', 255)->nullable();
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
