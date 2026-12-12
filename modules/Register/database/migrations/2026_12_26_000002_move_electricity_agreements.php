<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Modules\Register\Register\MoveElectricityAgreements;

return new class extends Migration
{
    public function up(): void
    {
        // The version and the signing date now live in the policy and its signatures; a row that only
        // keeps "info pack given on" has neither.
        Schema::table('electricity_agreements', function (Blueprint $table) {
            $table->string('version', 20)->nullable()->change();
            $table->date('signed_on')->nullable()->change();
        });

        app(MoveElectricityAgreements::class)();
    }

    public function down(): void {}
};
