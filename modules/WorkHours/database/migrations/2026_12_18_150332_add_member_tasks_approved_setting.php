<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\AddSettingToVersions;

return new class extends Migration
{
    public function up(): void
    {
        app(AddSettingToVersions::class)('wh.member_tasks_approved');
    }

    public function down(): void {}
};
