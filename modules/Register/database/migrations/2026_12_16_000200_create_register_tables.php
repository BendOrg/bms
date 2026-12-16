<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The register: groups and their members, lots and their owners, households and the people who live
 * there, carers, final accounts, managing agents and the changes owners make.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A database built by the migrations the baseline replaced has these already (#174).
        if (Schema::hasTable('lots') && DB::table(config('database.migrations.table'))->where('migration', '2026_12_10_000003_create_lots_tables')->exists()) {
            return;
        }

        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('groups');
            $table->enum('kind', ['focus_group', 'team', 'committee']);
            $table->string('name', 150);
            $this->housekeeping($table);
        });

        Schema::create('group_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('group_id')->constrained('groups');
            $table->enum('group_role', ['member', 'convenor'])->default('member');
            $this->housekeeping($table);

            $table->index(['contact_id', 'group_id']);
        });

        // A lot has no house number of its own: a lot with two households has two addresses, and each
        // household's label carries its own.
        Schema::create('lots', function (Blueprint $table) {
            $table->id();
            // Unique among current lots only, which the application checks: a lot added by mistake is
            // withdrawn (#186) and must not keep its number from the right lot.
            $table->string('lot_no', 20)->index();
            $table->decimal('unit_entitlement', 8, 2);
            $table->unsignedTinyInteger('households_count')->default(1);
            $table->text('notes')->nullable();
            $this->housekeeping($table);
        });

        Schema::create('lot_owners', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->foreignId('contact_id')->constrained('contacts');
            $table->date('owned_from');
            $table->date('owned_to')->nullable();
            // The owner who receives the lot's invoices.
            $table->boolean('receives_invoice')->default(false);
            $this->housekeeping($table);
            $table->index(['lot_id', 'owned_from']);
            // The organisation that receives notices for the owner (#105).
            $table->foreignId('agent_contact_id')->nullable()->constrained('contacts');
        });

        Schema::create('households', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->string('label', 60);
            $table->boolean('pays_electricity')->default(true);
            $table->boolean('does_work_hours')->default(true);
            $this->housekeeping($table);
        });

        Schema::create('occupancies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('household_id')->constrained('households');
            $table->enum('role', ['owner', 'tenant', 'family', 'visitor', 'house_sitter', 'other']);
            $table->date('moved_in');
            // The first day the person no longer lives there.
            $table->date('moved_out')->nullable();
            $table->date('expected_until')->nullable();
            // The one resident of a household who receives its bills, such as electricity, or work hours
            // where the policy has residents pay (#72).
            $table->boolean('receives_bills')->default(false);
            // A stay the person recorded for themselves on My details (#180). Nobody at the household has
            // vouched for it, so it opens no lot page.
            $table->boolean('self_declared')->default(false);
            $this->housekeeping($table);

            $table->index(['contact_id', 'moved_in']);
            $table->index(['household_id', 'moved_in']);
        });

        Schema::create('final_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('occupancy_id')->constrained('occupancies');
            $table->date('raised_on');
            $table->date('done_on')->nullable();
            $table->unsignedBigInteger('done_by')->nullable();
            $table->text('notes')->nullable();
            $this->housekeeping($table);
        });

        // A carer or parent who looks after a contact, dated like a stay: from a start date to the first
        // day the link no longer runs. A contact may have any number of carers.
        Schema::create('carer_links', function (Blueprint $table) {
            $table->id();
            // The person looked after.
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('carer_contact_id')->constrained('contacts');
            $table->date('from');
            // The first day the carer no longer looks after the person.
            $table->date('to')->nullable();
            $this->housekeeping($table);

            $table->index(['contact_id', 'from']);
            $table->index(['carer_contact_id', 'from']);
        });

        // The managing agent of a household's tenancy, as a dated record: the agent in force on a day is
        // the latest unwithdrawn record that applies from that day or earlier. No agent means none from
        // that date.
        Schema::create('household_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('household_id')->constrained('households');
            $table->date('applies_from');
            $this->housekeeping($table);
            $table->index(['household_id', 'applies_from']);
            $table->foreignId('agent_contact_id')->nullable()->constrained('contacts');
        });

        Schema::create('owner_changes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('lot_id')->constrained('lots');
            $table->foreignId('owner_contact_id')->constrained('contacts');
            $table->string('kind', 20);
            $table->foreignId('occupancy_id')->nullable()->constrained('occupancies');
            $table->foreignId('contact_id')->nullable()->constrained('contacts');
            $table->foreignId('checked_by')->nullable()->constrained('contacts');
            $table->dateTime('checked_at')->nullable();
            $table->timestamps();
            $table->index(['owner_contact_id', 'kind', 'created_at'], 'owner_changes_lookups');
            // The household the change was about, when it was about one (a managing agent).
            $table->foreignId('household_id')->nullable()->constrained('households');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('owner_changes');
        Schema::dropIfExists('household_agents');
        Schema::dropIfExists('carer_links');
        Schema::dropIfExists('final_accounts');
        Schema::dropIfExists('occupancies');
        Schema::dropIfExists('households');
        Schema::dropIfExists('lot_owners');
        Schema::dropIfExists('lots');
        Schema::dropIfExists('group_memberships');
        Schema::dropIfExists('groups');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->unsignedBigInteger('withdrawn_by')->nullable();
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
