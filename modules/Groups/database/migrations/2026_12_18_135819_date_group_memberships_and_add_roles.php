<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/*
 * Dated memberships and roles (#367). A membership is requested or current, counts from its "from" day to its
 * "until" day (the last day), and records who accepted it. What a person is called in a group (convenor,
 * representative, the CC's three officer seats) moves out of the membership into group_roles, dated the same
 * way. A convenor's membership becomes a plain membership and a convenor role from the day it was added.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('group_roles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('group_id')->constrained('groups');
            $table->enum('role', ['facilitator', 'secretary', 'treasurer', 'convenor', 'representative']);
            $table->foreignId('represents_group_id')->nullable()->constrained('groups');
            $table->foreignId('represents_contact_id')->nullable()->constrained('contacts');
            $table->date('from_date');
            $table->date('until_date')->nullable();
            $table->foreignId('ended_by')->nullable()->constrained('contacts');
            $table->timestamps();
            $table->dateTime('withdrawn_at')->nullable();
            $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
            $table->string('withdrawal_reason', 255)->nullable();
            $table->index(['group_id', 'role']);
        });

        Schema::table('group_memberships', function (Blueprint $table) {
            $table->enum('state', ['requested', 'current'])->default('current')->after('group_id');
            $table->date('from_date')->nullable()->after('state');
            $table->date('until_date')->nullable()->after('from_date');
            $table->foreignId('accepted_by')->nullable()->after('until_date')->constrained('contacts');
            $table->dateTime('accepted_at')->nullable()->after('accepted_by');
            $table->string('refusal_note', 500)->nullable()->after('accepted_at');
        });

        // The memberships there are count from the day they were added.
        DB::table('group_memberships')->update(['from_date' => DB::raw('COALESCE(DATE(created_at), CURDATE())')]);

        // A current convenor's membership stays, as a plain one, and the convenor role starts the same day.
        DB::table('group_roles')->insertUsing(
            ['contact_id', 'group_id', 'role', 'from_date', 'created_at', 'updated_at'],
            DB::table('group_memberships')
                ->select(['contact_id', 'group_id', DB::raw("'convenor'"), 'from_date', 'created_at', 'updated_at'])
                ->where('group_role', 'convenor')->whereNull('withdrawn_at'),
        );

        Schema::table('group_memberships', function (Blueprint $table) {
            $table->date('from_date')->nullable(false)->change();
            $table->dropColumn('group_role');
            // A person has at most one membership of a group that is requested, or current and not ended.
            $table->unsignedTinyInteger('open_key')->nullable()
                ->storedAs('CASE WHEN withdrawn_at IS NULL AND until_date IS NULL THEN 1 ELSE NULL END');
            $table->unique(['contact_id', 'group_id', 'open_key']);
        });
    }

    public function down(): void
    {
        Schema::table('group_memberships', function (Blueprint $table) {
            $table->enum('group_role', ['member', 'convenor'])->default('member')->after('group_id');
        });
        DB::table('group_memberships')
            ->whereNull('withdrawn_at')->whereNull('until_date')
            ->whereExists(fn ($q) => $q->from('group_roles')
                ->whereColumn('group_roles.contact_id', 'group_memberships.contact_id')
                ->whereColumn('group_roles.group_id', 'group_memberships.group_id')
                ->where('group_roles.role', 'convenor')->whereNull('group_roles.withdrawn_at')->whereNull('group_roles.until_date'))
            ->update(['group_role' => 'convenor']);

        Schema::table('group_memberships', function (Blueprint $table) {
            $table->dropUnique(['contact_id', 'group_id', 'open_key']);
            $table->dropColumn('open_key');
            $table->dropConstrainedForeignId('accepted_by');
            $table->dropColumn(['state', 'from_date', 'until_date', 'accepted_at', 'refusal_note']);
        });
        Schema::dropIfExists('group_roles');
    }
};
