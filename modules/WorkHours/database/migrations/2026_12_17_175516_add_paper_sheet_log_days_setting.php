<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\AddSettingToVersions;

/**
 * Brings wh.paper_sheet_log_days, the most days between a paper sheet's hand-in date and the day it is
 * logged (#202), into the existing versions of the Work Contributions Policy. Blank, as AddSettingToVersions
 * allows (#171): these versions were reviewed without it. Until a new, reviewed version gives a value,
 * logging a paper sheet stops with a message naming the setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        app(AddSettingToVersions::class)('wh.paper_sheet_log_days');
    }

    public function down(): void
    {
        // The blank lines stay: a version holds every setting of its policy, and the trail records them.
    }
};
