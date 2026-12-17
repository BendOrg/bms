<?php

use Modules\Core\Access\StarterGroups;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

// A database not rebuilt from seed may hold the auditors' group from before it was read-only (#158).

/** The auditors' group as an older BMS made it: not marked read-only. */
function olderAuditorsGroup(): AccessGroup
{
    $group = new AccessGroup(['key' => StarterGroups::AUDITORS, 'name' => 'Auditors', 'description' => 'Reads']);
    $group->save();
    $group->tick('view-audit', null);

    return $group;
}

it('marks an existing auditors group read-only, and audits it', function () {
    $group = olderAuditorsGroup();
    expect($group->fresh()->read_only)->toBeFalse();

    expect(StarterGroups::ensure(StarterGroups::AUDITORS)->read_only)->toBeTrue()
        ->and($group->fresh()->read_only)->toBeTrue()
        ->and(AuditEntry::query()->where('subject_type', $group->getMorphClass())->where('subject_id', $group->id)->where('action', 'update')->exists())->toBeTrue();

    // A second run changes nothing more.
    $entries = AuditEntry::query()->count();
    StarterGroups::ensure(StarterGroups::AUDITORS);
    expect(AuditEntry::query()->count())->toBe($entries);
});

it('stops with a message, changing nothing, when the existing auditors group changes things', function () {
    $group = olderAuditorsGroup();
    $group->tick('view-register', null);
    $group->tick('view-contacts', null);
    $group->tick('edit-register', null);

    expect(fn () => StarterGroups::ensure(StarterGroups::AUDITORS))->toThrow(DomainException::class, 'changes things');
    expect($group->fresh()->read_only)->toBeFalse();
});

it('stops when a member of the existing auditors group is a system admin or in a group that changes things', function () {
    $group = olderAuditorsGroup();
    $admin = Contact::factory()->systemAdmin()->inNoGroup()->create();
    $group->addMember($admin, null);

    expect(fn () => StarterGroups::ensure(StarterGroups::AUDITORS))->toThrow(DomainException::class, 'system admin');
    expect($group->fresh()->read_only)->toBeFalse();
});
