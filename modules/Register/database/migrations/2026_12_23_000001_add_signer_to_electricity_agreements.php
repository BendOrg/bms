<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Register\Models\ElectricityAgreement;
use Modules\Register\Models\Occupancy;

/**
 * The Electricity Agreement is signed by the resident who receives the household's bills, not by the
 * household. Earlier agreements are given the household's bill recipient today, saved through the model
 * so each is audited; a household where nobody receives the bills keeps its agreements without a signer.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('electricity_agreements', function (Blueprint $table) {
            $table->foreignId('contact_id')->nullable()->after('household_id')->constrained('contacts');
        });

        $payers = Occupancy::current()->whereNull('moved_out')->where('receives_bills', true)
            ->pluck('contact_id', 'household_id');
        foreach (ElectricityAgreement::current()->whereIn('household_id', $payers->keys())->get() as $agreement) {
            $agreement->contact_id = $payers[$agreement->household_id];
            $agreement->save();
        }
    }

    public function down(): void
    {
        Schema::table('electricity_agreements', function (Blueprint $table) {
            $table->dropConstrainedForeignId('contact_id');
        });
    }
};
