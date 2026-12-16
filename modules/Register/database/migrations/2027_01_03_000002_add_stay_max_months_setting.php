<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\AddSettingToVersions;

/**
 * Every existing version of the BMS Application Policy gets the new setting register.stay_max_months,
 * blank (#180). A blank value is no value: nobody can record a stay of their own until a reviewed version
 * sets it. Data only, in a migration of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AddSettingToVersions::class)('register.stay_max_months', '');
    }

    public function down(): void
    {
        // The setting lines added to the policy versions stay: versions are written once.
    }
};
