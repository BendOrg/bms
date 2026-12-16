<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The migrations of every module were squashed into one baseline before go-live (#174). A new database
 * (production, tests, migrate:fresh) has none of the old migrations recorded, and this does nothing.
 *
 * A database built by the old migrations (staging, a developer's copy) already has the tables. Here it
 * gets the few changes the baseline made on purpose: the unused policy_settings table goes, and so do the
 * always-empty actor_name, actor_email and ip of audit_entries and contacts.email_verified_at;
 * audit_entries.user_id gets an index. Each baseline migration after this one then finds its tables there
 * and leaves them as they are. The old migrations stay recorded, so the baselines can tell.
 *
 * It refuses, changing nothing, when only part of the old migrations ran, or when audit entries still hold
 * an actor or IP in those columns (entries from before personal slots, whose fingerprints need them).
 * Rebuild such a database with migrate:fresh --seed (on staging: the "reset staging data" workflow).
 */
return new class extends Migration
{
    /** Every migration the baseline replaced. */
    public const OLD = [
        '0001_01_01_000000_create_users_table',
        '2026_12_04_000001_create_audit_entries_table',
        '2026_12_04_000004_create_policy_settings_table',
        '2026_12_10_000002_create_groups_tables',
        '2026_12_10_000003_create_lots_tables',
        '2026_12_10_000004_create_occupancies_table',
        '2026_12_10_000005_create_electricity_agreements_table',
        '2026_12_10_000006_create_final_accounts_table',
        '2026_12_10_000008_create_carer_links_table',
        '2026_12_11_000001_add_actor_to_audit_entries',
        '2026_12_11_000002_drop_street_no_from_lots',
        '2026_12_15_000001_create_wh_projects_table',
        '2026_12_15_000002_create_wh_tasks_table',
        '2026_12_15_000003_create_wh_paper_sheets_table',
        '2026_12_15_000004_create_wh_entries_table',
        '2026_12_15_000005_create_wh_exemptions_table',
        '2026_12_15_000006_create_wh_board_jobs_table',
        '2026_12_20_000001_add_receives_invoice_to_lot_owners',
        '2026_12_21_000001_add_receives_bills_to_occupancies',
        '2026_12_22_000001_create_currency_choices_table',
        '2026_12_23_000001_add_signer_to_electricity_agreements',
        '2026_12_24_000001_create_ip_blocks_table',
        '2026_12_25_000001_create_module_switches_table',
        '2026_12_26_000001_create_policies_tables',
        '2026_12_26_000001_create_policy_signatures_table',
        '2026_12_26_000001_create_wh_periods_table',
        '2026_12_26_000002_move_electricity_agreements',
        '2026_12_26_000002_move_setting_lines_into_versions',
        '2026_12_27_000001_create_access_groups_tables',
        '2026_12_27_000002_replace_access_level_with_login',
        '2026_12_28_000001_create_audit_personal_table',
        '2026_12_28_000002_create_removal_requests_table',
        '2026_12_29_000001_drop_birth_date_from_contacts',
        '2026_12_30_000001_add_address_for_service_to_contacts',
        '2026_12_30_000002_add_agents_to_ownerships_and_stays',
        '2026_12_31_000001_create_owner_changes',
        '2027_01_01_000001_create_household_agents',
        '2027_01_01_000002_add_household_to_owner_changes',
        '2027_01_01_000003_drop_managing_agent_from_occupancies',
        '2027_01_02_000001_agents_as_contacts',
        '2027_01_03_000001_add_self_declared_to_occupancies',
        '2027_01_03_000001_create_two_step_tables',
        '2027_01_03_000002_add_stay_max_months_setting',
        '2027_01_03_000003_lot_number_unique_among_current_lots',
        '2027_01_04_000001_add_leaving_grace_days_setting',
        '2027_01_04_000001_add_read_only_to_access_groups',
        '2027_01_10_000001_create_wh_period_bills_tables',
    ];

    public function up(): void
    {
        $recorded = DB::table(config('database.migrations.table'))->whereIn('migration', self::OLD)->pluck('migration')->all();
        if ($recorded === []) {
            return;
        }

        $missing = array_values(array_diff(self::OLD, $recorded));
        if ($missing !== []) {
            throw new RuntimeException('This database ran only part of the migrations from before the baseline of #174 (not '.implode(', ', $missing).'). Rebuild it with migrate:fresh --seed; on staging, run the "reset staging data" workflow.');
        }

        $legacy = DB::table('audit_entries')
            ->where(fn ($q) => $q->whereNotNull('actor_name')->orWhereNotNull('actor_email')->orWhereNotNull('ip'))
            ->exists();
        if ($legacy) {
            throw new RuntimeException('This database holds audit entries written before personal slots, which the baseline of #174 no longer checks. Rebuild it with migrate:fresh --seed; on staging, run the "reset staging data" workflow.');
        }

        Schema::dropIfExists('policy_settings');
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->dropColumn(['actor_name', 'actor_email', 'ip']);
        });
        Schema::table('audit_entries', function (Blueprint $table) {
            $table->index('user_id');
        });
        Schema::table('contacts', function (Blueprint $table) {
            $table->dropColumn('email_verified_at');
        });
    }

    public function down(): void
    {
        throw new LogicException('The baseline is never rolled back. Rebuild a local database with migrate:fresh instead.');
    }
};
