<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * What residents and owners have signed or chosen: signatures of document policies, the info pack of
 * the electricity agreement, and the currency an owner pays their work-hour bill in.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('policy_signatures') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_26_000001_create_policy_signatures_table')->exists()) {
            return;
        }

        // The Electricity Agreement's version and signing date live in its policy and the signatures;
        // a row that only keeps "info pack given on" has neither. It is signed by the resident who
        // receives the household's bills, not by the household.
        Schema::create('electricity_agreements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households');
            $table->foreignId('contact_id')->nullable()->constrained('contacts');
            $table->string('version', 20)->nullable();
            $table->date('signed_on')->nullable();
            $table->date('info_pack_given_on')->nullable();
            $this->housekeeping($table);
        });

        // Which currency a lot owner pays their work-hour bill in: Australian dollars or the alternative
        // currency that wh.alt_currency_name names (Sapphs). Dated like a signed policy: each choice runs
        // from its date until a later one, and a mistake is withdrawn, never edited.
        Schema::create('currency_choices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_owner_id')->constrained('lot_owners');
            $table->string('currency', 20);
            $table->date('effective_from');
            $table->string('notes', 500)->nullable();
            $this->housekeeping($table);

            $table->index(['lot_owner_id', 'effective_from']);
        });

        Schema::create('policy_signatures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('policy_version_id')->constrained('policy_versions');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('household_id')->nullable()->constrained('households');
            $table->date('signed_on');
            $table->unsignedBigInteger('recorded_by')->nullable();
            $this->housekeeping($table);

            $table->index(['policy_version_id', 'contact_id', 'household_id'], 'policy_signatures_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('policy_signatures');
        Schema::dropIfExists('currency_choices');
        Schema::dropIfExists('electricity_agreements');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
