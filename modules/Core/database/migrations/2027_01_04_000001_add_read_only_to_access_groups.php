<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Audit\AuditTrail;

/**
 * A read-only access group never changes anything (#158). The starter groups that only read (the auditors')
 * get the flag where they already exist; a new BMS gets it from StarterGroups.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('access_groups', function (Blueprint $table) {
            $table->boolean('read_only')->default(false)->after('description');
        });

        foreach (StarterGroups::readOnlyKeys() as $key) {
            $id = DB::table('access_groups')->where('key', $key)->value('id');
            if ($id === null) {
                continue;
            }
            // A schema change on an existing row: the model never edits the flag, so it is set here and audited.
            DB::table('access_groups')->where('id', $id)->update(['read_only' => true]);
            AuditTrail::asSystem(fn () => AuditTrail::record('core', 'group_read_only',
                'Access group '.AuditTrail::freeText((string) DB::table('access_groups')->where('id', $id)->value('name')).' now only reads: it can hold no ability that changes things.'));
        }
    }

    public function down(): void
    {
        Schema::table('access_groups', function (Blueprint $table) {
            $table->dropColumn('read_only');
        });
    }
};
