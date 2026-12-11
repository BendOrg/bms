<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which currency a lot owner pays their work-hour bill in: Australian dollars or the alternative currency
 * that wh.alt_currency_name names (Sapphs). Dated like a signed policy: each choice runs from its date until
 * a later one, and a mistake is withdrawn, never edited.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('currency_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_owner_id')->constrained('lot_owners');
            $table->string('currency', 20);
            $table->date('effective_from');
            $table->string('notes', 500)->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['lot_owner_id', 'effective_from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('currency_choices');
    }
};
