<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wh_org_deals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->date('from_date');
            $table->boolean('pools');
            $table->string('decision_ref', 80);
            $table->string('notes', 500)->nullable();
            $table->foreignId('created_by')->constrained('contacts');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['contact_id', 'from_date']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('wh_org_deals');
    }
};
