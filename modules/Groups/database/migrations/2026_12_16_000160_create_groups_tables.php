<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bend's groups (the Coordination Committee, focus groups and teams), their members and the roles people hold in
 * them, created in their final shape in the Groups module (#365, #367, ruling in #363). A baseline: the register
 * made the first two tables until they moved here, and no production database ever had them, so a database built
 * before the move is rebuilt with migrate:fresh --seed rather than migrated (docs/operations.md).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('groups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parent_id')->nullable()->constrained('groups');
            $table->enum('kind', ['focus_group', 'team', 'committee']);
            $table->string('name', 150);
            $this->housekeeping($table);
            // No two current groups side by side share a name (#193). A top-level group has no parent row to
            // lock before the check, so the database holds the rule: the key is the parent (0 for none) and
            // the name while the group is current, and null once it is withdrawn. MariaDB allows many nulls.
            $table->string('current_name_key', 170)->nullable()
                ->storedAs("CASE WHEN withdrawn_at IS NULL THEN CONCAT(COALESCE(parent_id, 0), '/', name) ELSE NULL END")
                ->unique();
            // There is one Coordination Committee, the root of the tree (#366). Nothing above it can be locked
            // before the check, so the database holds this rule too: the key is 1 while a committee is current
            // and null otherwise, and a second current committee breaks the unique key.
            $table->unsignedTinyInteger('current_committee_key')->nullable()
                ->storedAs("CASE WHEN kind = 'committee' AND withdrawn_at IS NULL THEN 1 ELSE NULL END")
                ->unique();
        });

        // A membership is requested or current, counts from its "from" day to its "until" day (the last day), and
        // records who accepted it; a refused request keeps the note the person read (#367, #369).
        Schema::create('group_memberships', function (Blueprint $table) {
            $table->id();
            $table->foreignId('contact_id')->constrained('contacts');
            $table->foreignId('group_id')->constrained('groups');
            $table->enum('state', ['requested', 'current'])->default('current');
            $table->date('from_date');
            $table->date('until_date')->nullable();
            $table->foreignId('accepted_by')->nullable()->constrained('contacts');
            $table->dateTime('accepted_at')->nullable();
            $table->string('refusal_note', 500)->nullable();
            $this->housekeeping($table);
            // A person has at most one membership of a group that is requested, or current and not ended.
            $table->unsignedTinyInteger('open_key')->nullable()
                ->storedAs('CASE WHEN withdrawn_at IS NULL AND until_date IS NULL THEN 1 ELSE NULL END');
            $table->unique(['contact_id', 'group_id', 'open_key']);
        });

        // What a person is called in a group (convenor, representative, the committee's three officer seats),
        // dated like a membership; a representative speaks for one group or one organisation (#367).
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
            $this->housekeeping($table);
            $table->index(['group_id', 'role']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('group_roles');
        Schema::dropIfExists('group_memberships');
        Schema::dropIfExists('groups');
    }

    private function housekeeping(Blueprint $table): void
    {
        $table->timestamps();
        $table->dateTime('withdrawn_at')->nullable();
        $table->foreignId('withdrawn_by')->nullable()->constrained('contacts');
        $table->string('withdrawal_reason', 255)->nullable();
    }
};
