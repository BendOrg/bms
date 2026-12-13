<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Policies\AddSettingToVersions;

/**
 * Removal requests (#76): a person's request to have their data removed, prepared by one officer and
 * confirmed by another. The request holds no name or other personal text. A removed contact keeps its
 * row, with removed_at and the request that removed it, and its names become null. Every existing
 * version of the BMS Application Policy gets the new setting core.roll_keep_years, blank.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('removal_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->dateTime('asked_at');
            $table->enum('asked_how', ['on_page', 'email', 'paper']);
            // The person, their carer, or an officer who recorded a request made by email or on paper.
            $table->unsignedBigInteger('asked_by');
            $table->unsignedBigInteger('prepared_by')->nullable();
            $table->dateTime('prepared_at')->nullable();
            $table->unsignedBigInteger('confirmed_by')->nullable();
            $table->dateTime('confirmed_at')->nullable();
            $table->enum('status', ['asked', 'prepared', 'waiting', 'done', 'withdrawn'])->default('asked');
            $table->unsignedBigInteger('bills_settled_by')->nullable();
            $table->dateTime('bills_settled_at')->nullable();
            $table->string('bills_note', 500)->nullable();
            $table->dateTime('now_wiped_at')->nullable();
            $table->dateTime('rest_wiped_at')->nullable();
            $table->date('roll_until')->nullable();
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->unsignedBigInteger('withdrawn_by')->nullable();
            $table->string('withdrawal_reason', 255)->nullable();

            $table->index(['contact_id', 'status']);
            $table->index('status');
        });

        Schema::table('contacts', function (Blueprint $table) {
            // A removed person's names are wiped; the list shows "Removed person 123" instead.
            $table->string('first_name', 100)->nullable()->change();
            $table->string('last_name', 100)->nullable()->change();
            $table->dateTime('removed_at')->nullable()->after('withdrawal_reason');
            $table->unsignedBigInteger('removal_request_id')->nullable()->after('removed_at');
        });

        app(AddSettingToVersions::class)('core.roll_keep_years', '');
    }

    public function down(): void
    {
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn(['removed_at', 'removal_request_id']);
        });
        Schema::dropIfExists('removal_requests');
        // The setting lines added to the policy versions stay: versions are written once.
    }
};
