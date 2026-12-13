<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Access groups (#88): named sets of ticked abilities, and the people in them. Ticks and memberships
 * are withdrawn with a reason, never deleted. granted_by and added_by are null when BMS itself did it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('access_groups', function (Blueprint $table) {
            $table->id();
            $table->string('key', 60)->unique();
            $table->string('name', 120);
            $table->text('description');
            $table->timestamps();
            $this->withdrawn($table);
        });

        Schema::create('access_group_abilities', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_group_id')->constrained('access_groups');
            $table->string('ability', 80);
            $table->foreignId('granted_by')->nullable()->constrained('contacts');
            $table->timestamps();
            $this->withdrawn($table);

            $table->index(['access_group_id', 'ability']);
        });

        Schema::create('access_group_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('access_group_id')->constrained('access_groups');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('added_by')->nullable()->constrained('contacts');
            $table->timestamps();
            $this->withdrawn($table);

            $table->index(['access_group_id', 'contact_id']);
            $table->index('contact_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_group_members');
        Schema::dropIfExists('access_group_abilities');
        Schema::dropIfExists('access_groups');
    }

    private function withdrawn(Blueprint $table): void
    {
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
