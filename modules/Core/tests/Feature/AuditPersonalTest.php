<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\AuditTrailIsAppendOnly;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\PersonalText;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\AuditPersonal;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;

uses(RefreshDatabase::class);

function personalActor(): Contact
{
    $actor = Contact::factory()->create(['first_name' => 'Olive', 'last_name' => 'Officer', 'email' => 'olive@example.test']);
    test()->actingAs($actor);

    return $actor;
}

it('keeps personal text out of the entry and its fingerprint covers only digests', function () {
    personalActor();
    $c = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Citizen']);

    $entry = AuditTrail::record('core', 'test', '{p} joined', personal: ['p' => ['contact' => $c->id, 'value' => 'Jane Citizen']]);

    $row = DB::table('audit_entries')->where('id', $entry->id)->first();
    expect($row->summary)->toBe('{p} joined')
        ->and($row->actor_name)->toBeNull()
        ->and($row->actor_email)->toBeNull()
        ->and($row->ip)->toBeNull()
        ->and($row->personal_digest)->toHaveLength(64)
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->orderBy('slot')->pluck('slot')->all())
        ->toBe(['actor_email', 'actor_name', 'ip', 'p'])
        ->and(json_encode($row))->not->toContain('Jane')->not->toContain('Olive')
        ->and($entry->fresh()->text())->toBe('Jane Citizen joined')
        ->and($entry->fresh()->actorShown())->toBe('Olive Officer')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('resolves contact tokens to the name at the time', function () {
    personalActor();
    $c = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Citizen']);
    $org = Contact::factory()->organisation('Made-up Trust')->create(['first_name' => 'Tom', 'last_name' => 'Trustee']);

    $entry = AuditTrail::record('core', 'test', "{$c->auditRef()} moved in with {$org->auditRef()}");
    $c->update(['first_name' => 'Janet']);

    expect($entry->fresh()->text())->toBe('Jane Citizen moved in with Made-up Trust')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', "contact:{$c->id}")->value('contact_id'))->toBe($c->id)
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('wipes a person and the chain still checks', function () {
    $jane = personalActor();
    $bob = Contact::factory()->create(['first_name' => 'Bob', 'last_name' => 'Builder']);

    $first = AuditTrail::record('core', 'test', "{$bob->auditRef()} was added by {$jane->auditRef()}");
    $second = AuditTrail::record('core', 'test', "{$bob->auditRef()} paid");
    $this->actingAs($bob);
    $third = AuditTrail::record('core', 'test', "{$jane->auditRef()} was thanked");

    // Her name in two entries, her name, email and IP as the actor of two, and her own details.
    $hers = DB::table('audit_personal')->where('contact_id', $jane->id)->count();
    expect($hers)->toBeGreaterThan(8)
        ->and(PersonalText::wipe($jane->id))->toBe($hers);

    $rows = DB::table('audit_personal')->where('contact_id', $jane->id)->get();
    expect($rows)->toHaveCount($hers)
        ->and($rows->pluck('value')->filter()->all())->toBe([])
        ->and($rows->pluck('salt')->filter()->all())->toBe([])
        ->and($rows->pluck('wiped_at')->filter()->count())->toBe($hers)
        ->and($first->fresh()->text())->toBe("Bob Builder was added by Removed person {$jane->id}")
        ->and($first->fresh()->actorShown())->toBe("Removed person {$jane->id}")
        ->and($second->fresh()->text())->toBe('Bob Builder paid')
        ->and($third->fresh()->text())->toBe("Removed person {$jane->id} was thanked")
        ->and($third->fresh()->actorShown())->toBe('Bob Builder')
        ->and(ChainCheck::run()->intact)->toBeTrue()
        ->and(PersonalText::wipe($jane->id))->toBe(0);
});

it('shows a wiped value with no contact as a removed person', function () {
    $entry = AuditTrail::record('core', 'test', '{p} rang', personal: ['p' => ['contact' => null, 'value' => 'A caller']]);
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->update(['value' => null, 'salt' => null, 'wiped_at' => now()]);

    expect($entry->fresh()->text())->toBe('a removed person rang')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('notices a changed personal value', function () {
    personalActor();
    $c = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Citizen']);
    $entry = AuditTrail::record('core', 'test', '{p} joined', personal: ['p' => ['contact' => $c->id, 'value' => 'Jane Citizen']]);

    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'p')->update(['value' => 'John Citizen']);

    $result = ChainCheck::run();
    expect($result->intact)->toBeFalse()
        ->and($result->reason)->toBe('row_hash')
        ->and($result->brokenAtSeq)->toBe($entry->seq);
});

it('notices a removed or added personal row', function () {
    $c = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Citizen']);
    $entry = AuditTrail::record('core', 'test', '{p} joined', personal: ['p' => ['contact' => $c->id, 'value' => 'Jane Citizen']]);
    $plain = AuditTrail::record('core', 'test', 'Nothing personal');

    DB::table('audit_personal')->insert(['audit_entry_id' => $plain->id, 'slot' => 'x', 'contact_id' => null, 'value' => null, 'salt' => null, 'digest' => str_repeat('a', 64)]);
    expect(ChainCheck::run()->brokenAtSeq)->toBe($plain->seq);

    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->delete();
    expect(ChainCheck::run()->brokenAtSeq)->toBe($entry->seq);
});

it('keeps the fingerprint of entries written before personal slots', function () {
    $happened = now()->format(AuditTrail::DATE_FORMAT);
    $hash = AuditTrail::fingerprint(AuditTrail::GENESIS_HASH, 1, $happened, 7, '10.0.0.1', 'core', 'test', null, null, 'Old Name did it', null, null, 'Old Name', 'old@example.test');
    DB::table('audit_entries')->insert([
        'seq' => 1, 'happened_at' => $happened, 'user_id' => 7, 'actor_name' => 'Old Name', 'actor_email' => 'old@example.test',
        'ip' => '10.0.0.1', 'module' => 'core', 'action' => 'test', 'summary' => 'Old Name did it', 'prev_hash' => AuditTrail::GENESIS_HASH, 'row_hash' => $hash,
    ]);
    DB::table('audit_head')->where('id', 1)->update(['last_seq' => 1, 'last_hash' => $hash]);

    AuditTrail::record('core', 'test', 'A new entry after it');

    $old = AuditEntry::query()->where('seq', 1)->sole();
    expect($old->personal_digest)->toBeNull()
        ->and($old->text())->toBe('Old Name did it')
        ->and($old->actorShown())->toBe('Old Name')
        ->and(ChainCheck::run()->intact)->toBeTrue();

    DB::table('audit_entries')->where('seq', 1)->update(['actor_name' => 'Someone Else']);
    expect(ChainCheck::run()->brokenAtSeq)->toBe(1);
});

it("puts a model's personal fields into slots", function () {
    personalActor();
    $c = Contact::factory()->inNoGroup()->create(['first_name' => 'Jane', 'last_name' => 'Citizen', 'email' => 'jane-old@example.test']);

    $c->update(['email' => 'jane-new@example.test']);

    $entries = AuditEntry::query()->where('subject_type', $c->getMorphClass())->where('subject_id', $c->id);
    $entry = (clone $entries)->where('action', 'update')->latest('seq')->first();
    $create = (clone $entries)->where('action', 'create')->sole();
    $raw = DB::table('audit_entries')->get()->map(fn ($r) => json_encode($r))->implode("\n");

    expect($entry->before_values)->toBe(['email' => '{before.email}'])
        ->and($entry->after_values)->toBe(['email' => '{after.email}'])
        ->and($entry->beforeShown()['email'])->toBe('jane-old@example.test')
        ->and($entry->afterShown()['email'])->toBe('jane-new@example.test')
        ->and($create->after_values['first_name'])->toBe('{after.first_name}')
        ->and($create->afterShown()['first_name'])->toBe('Jane')
        ->and(DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'before.email')->value('contact_id'))->toBe($c->id)
        ->and($raw)->not->toContain('jane-old')->not->toContain('Citizen')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('refuses to update or delete audit_personal rows except by wiping', function () {
    $c = Contact::factory()->create();
    $entry = AuditTrail::record('core', 'test', '{p} joined', personal: ['p' => ['contact' => $c->id, 'value' => 'Jane Citizen']]);
    $row = AuditPersonal::query()->where('audit_entry_id', $entry->id)->where('slot', 'p')->sole();

    expect(function () use ($row) {
        $row->value = 'Changed';
        $row->save();
    })->toThrow(AuditTrailIsAppendOnly::class)
        ->and(fn () => $row->delete())->toThrow(AuditTrailIsAppendOnly::class)
        ->and(DB::table('audit_personal')->where('id', $row->id)->value('value'))->toBe('Jane Citizen');
});

it('refuses a slot it keeps for the actor', function () {
    AuditTrail::record('core', 'test', '{ip}', personal: ['ip' => ['contact' => null, 'value' => '1.2.3.4']]);
})->throws(InvalidArgumentException::class, 'ip');

it('takes braces typed into a reason as text, not as slots', function () {
    $actor = personalActor();
    $named = Contact::factory()->create(['first_name' => 'Hidden', 'last_name' => 'Namesake']);
    $group = AccessGroup::query()->forceCreate(['key' => 'made-up-team', 'name' => 'Made-up team', 'description' => 'Made-up']);
    $member = Contact::factory()->create();
    $group->addMember($member, $actor);
    $reason = "Made-up: {contact:999999} and {contact:{$named->id}} from {ip} {email}";

    AccessGroupMember::query()->current()->where('contact_id', $member->id)->where('access_group_id', $group->id)->sole()
        ->withdrawBy($actor, $reason);
    $entry = AuditEntry::query()->where('action', 'withdraw')->latest('id')->firstOrFail();

    expect($entry->text())->toContain('(contact:999999)')
        ->and($entry->text())->toContain('(ip) (email)')
        ->and($entry->text())->not->toContain('Hidden Namesake')
        ->and($entry->text())->not->toContain('127.0.0.1')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('takes braces in a typed group name as text', function () {
    personalActor();
    AccessGroup::query()->forceCreate(['key' => 'made-up', 'name' => 'Made-up {ip}', 'description' => 'Made-up']);

    expect(AuditEntry::query()->latest('id')->firstOrFail()->text())->toContain('Made-up (ip)')->not->toContain('127.0.0.1');
});

it('takes as text every brace in a summary that is not a token the caller gave (#173)', function () {
    personalActor();
    $named = Contact::factory()->create(['first_name' => 'Hidden', 'last_name' => 'Namesake']);

    $entry = AuditTrail::record('core', 'test', 'Odd {contact:999999}, {ip}, {actor_email}, {nothing} and {email}',
        personal: ['email' => ['contact' => $named->id, 'value' => 'hidden@example.test']]);

    expect($entry->summary)->toBe('Odd (contact:999999), (ip), (actor_email), (nothing) and {email}')
        ->and($entry->text())->toContain('and hidden@example.test')
        ->and($entry->text())->not->toContain('127.0.0.1')
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('takes a note on a module switch as text (#173)', function () {
    personalActor();
    $named = Contact::factory()->create(['first_name' => 'Hidden', 'last_name' => 'Namesake']);

    app(ModuleRegistry::class)->switchTo('workhours', false, "Asked by {contact:{$named->id}} from {ip}");
    $entry = AuditEntry::query()->where('module', 'core')->where('action', 'create')->latest('id')->firstOrFail();

    expect($entry->text())->toContain("(contact:{$named->id}) from (ip)")
        ->and($entry->text())->not->toContain('Hidden Namesake');
});

it('takes the module filter of the CSV download as text (#173)', function () {
    $named = Contact::factory()->create(['first_name' => 'Hidden', 'last_name' => 'Namesake']);
    $this->actingAs(Contact::factory()->inGroup('auditors')->create());

    $this->get('/audit.csv?module='.urlencode("{contact:{$named->id}}"))->assertOk()->streamedContent();
    $this->get('/audit.csv?module='.urlencode('{contact:999999}'))->assertOk()->streamedContent();
    $entry = AuditEntry::query()->where('action', 'download')->latest('id')->firstOrFail();

    expect($entry->summary)->toContain('module=(contact:999999)')
        ->and(AuditEntry::query()->where('action', 'download')->get()->map->text()->implode(' '))->not->toContain('Hidden Namesake');
});
