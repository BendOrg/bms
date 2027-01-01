<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A job takes hours as they are worked, and is finished on the last day with hours (#476). Jobs claimed before finished on
 * the day of their claim; their tasks close now, as a completed job's task does.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wh_board_jobs', function (Blueprint $table) {
            $table->date('finished_on')->nullable()->after('taken_at');
        });

        $done = DB::table('wh_board_jobs')->whereIn('state', ['claimed', 'done'])->whereNull('withdrawn_at')->orderBy('id')
            ->get(['id', 'task_id', 'taken_by_contact_id', 'claimed_at', 'claim_entry_id', 'updated_at']);
        foreach ($done as $job) {
            $day = $job->claim_entry_id === null ? null : DB::table('wh_entries')->where('id', $job->claim_entry_id)->value('work_date');
            $closedAt = $job->claimed_at ?? $job->updated_at;
            DB::table('wh_board_jobs')->where('id', $job->id)->update(['finished_on' => $day ?? substr((string) $closedAt, 0, 10)]);
            DB::table('wh_tasks')->where('id', $job->task_id)->where('status', 'listed')
                ->update(['status' => 'closed', 'closed_at' => $closedAt, 'closed_by' => $job->taken_by_contact_id]);
        }
    }

    public function down(): void
    {
        Schema::table('wh_board_jobs', function (Blueprint $table) {
            $table->dropColumn('finished_on');
        });
    }
};
