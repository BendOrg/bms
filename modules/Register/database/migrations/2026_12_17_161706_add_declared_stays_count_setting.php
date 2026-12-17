<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\AddSettingToVersions;

/**
 * Brings register.declared_stays_count, what a stay a resident declares themselves counts for (#180), into
 * the existing versions of the BMS Application Policy. Blank, as AddSettingToVersions allows (#171): these
 * versions were reviewed without it. Until a new, reviewed version gives a value, anything that a declared,
 * unconfirmed stay would change stops with a message naming the setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AddSettingToVersions::class)('register.declared_stays_count');
    }

    public function down(): void
    {
        // The blank lines stay: a version holds every setting of its policy, and the trail records them.
    }
};
