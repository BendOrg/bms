<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Addresses blocked from the log-in and password pages after too many failed log-ins (#78).
 * A block ends by itself at blocked_until; an officer who lifts it early withdraws it with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ip_blocks', function (Blueprint $table) {
            $table->id();
            $table->string('ip_address', 45);
            $table->unsignedInteger('failures');
            $table->dateTime('blocked_until');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['ip_address', 'blocked_until']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ip_blocks');
    }
};
