<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Module switches (#75): rows are only added, and the newest row for a module decides its state.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('module_switches', function (Blueprint $table) {
            $table->id();
            $table->string('module', 40);
            $table->string('state', 3);
            $table->string('note', 200);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index('module');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('module_switches');
    }
};
