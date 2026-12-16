<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\AddSettingToVersions;

/**
 * Every existing version of the BMS Application Policy gets the new setting core.leaving_grace_days,
 * blank (#181). A blank value is no value: the nightly leavers job stops, and makes nobody a leaving user,
 * until a reviewed version sets it. Data only, in a migration of its own.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AddSettingToVersions::class)('core.leaving_grace_days', '');
    }

    public function down(): void
    {
        // The setting lines added to the policy versions stay: versions are written once.
    }
};
