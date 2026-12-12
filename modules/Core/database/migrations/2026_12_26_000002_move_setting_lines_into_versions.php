<?php

use Illuminate\Database\Migrations\Migration;
use Modules\Core\Policies\MoveSettingLines;

return new class extends Migration
{
    public function up(): void
    {
        app(MoveSettingLines::class)();
    }

    public function down(): void
    {
        // The old policy_settings table is left in place and untouched, so there is nothing to undo.
    }
};
