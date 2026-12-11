<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A carer or parent who looks after a contact, dated like a stay: from a start date to the
 * first day the link no longer runs. A contact may have any number of carers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('carer_links', function (Blueprint $table) {
            $table->id();
            // The person looked after.
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('carer_contact_id')->constrained('contacts');
            $table->date('from');
            // The first day the carer no longer looks after the person.
            $table->date('to')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['contact_id', 'from']);
            $table->index(['carer_contact_id', 'from']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('carer_links');
    }
};
