<?php

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Access\StarterGroups;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\PersonalText;
use Modules\Core\Logins\ChangeLoginEmail;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Logins\SendForgotLink;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\Household;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;
use Modules\Register\Models\PolicySignature;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Task;
use Modules\WorkHours\tests\Feature\RulesFixture;

uses(RefreshDatabase::class);

const ZQ_IP = '203.0.113.77';

it('writes no personal text into any entry', function () {
    Mail::fake();
    StarterGroups::ensureAll();
    RulesFixture::save();
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00'));

    $admin = Contact::factory()->systemAdmin()->create(['first_name' => 'Ada', 'last_name' => 'Admin']);
    $this->actingAs($admin);
    $zq = Contact::factory()->withoutLogin()->create([
        'first_name' => 'Zebedee', 'last_name' => 'Quux', 'email' => 'zq@example.test', 'phone' => '0400 123 456',
    ]);
    $carer = Contact::factory()->create();
    $group = AccessGroup::query()->whereNull('withdrawn_at')->orderBy('id')->first();

    // Moves in and out, owns a lot, is cared for.
    $household = Household::factory()->create(['lot_id' => ($lot = Lot::factory()->create())->id]);
    $occupancy = Occupancy::factory()->create(['contact_id' => $zq->id, 'household_id' => $household->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
    LotOwner::factory()->create(['lot_id' => $lot->id, 'contact_id' => $zq->id, 'owned_from' => '2019-01-01']);
    $link = CarerLink::factory()->create(['contact_id' => $zq->id, 'carer_contact_id' => $carer->id]);
    $link->withdraw('Made-up mistake');
    $occupancy->forceFill(['moved_out' => '2026-12-01'])->save();

    // A log-in: invited, email changed, switched off and on, kind changed, mailed a forgot link.
    app(InviteUser::class)->giveLogin($zq, $admin, LoginKind::User, [$group]);
    app(ChangeLoginEmail::class)($zq, 'zq2@example.test', $admin);
    $this->patch("/contacts/{$zq->id}/switch-off", ['reason' => 'Made-up reason'])->assertSessionHasNoErrors();
    $this->patch("/contacts/{$zq->id}/switch-on")->assertSessionHasNoErrors();
    $this->post("/contacts/{$zq->id}/login", ['login' => 'system_admin']);
    SendForgotLink::dispatchSync($zq->id);

    // He acts himself, from his own address.
    $task = Task::factory()->approved()->create();
    $this->actingAs($zq->fresh())->withServerVariables(['REMOTE_ADDR' => ZQ_IP])
        ->post('/work-hours/record', ['task_id' => $task->id, 'work_date' => '2027-01-15', 'hours' => '2', 'note' => 'Made-up weeding']);
    PolicySignature::factory()->create(['contact_id' => $zq->id]);

    // Failed log-ins for his email, from another address, until it is blocked.
    for ($i = 0; $i < 10; $i++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post('/login', ['email' => 'zq2@example.test', 'password' => 'wrong-'.$i]);
    }

    // He logs in and out, and asks for a link, and an unknown address asks too.
    $zq->fresh()->forceFill(['password' => 'a-made-up-pass-123'])->save();
    auth()->logout();
    $this->withServerVariables(['REMOTE_ADDR' => ZQ_IP])->post('/login', ['email' => 'zq2@example.test', 'password' => 'a-made-up-pass-123']);
    $this->withServerVariables(['REMOTE_ADDR' => ZQ_IP])->post('/logout');
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post('/password/forgot', ['email' => 'zq2@example.test']);
    $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.9'])->post('/password/forgot', ['email' => 'zq3@example.test']);

    // Removed from the group, then withdrawn.
    $this->actingAs($admin);
    $zq->fresh()->withdraw('Made-up leaver');

    expect(DB::table('audit_entries')->count())->toBeGreaterThan(15);

    // Every flow really ran, so a silently refused request cannot pass this test.
    $actions = DB::table('audit_entries')->distinct()->pluck('action')->all();
    foreach (['create', 'withdraw', 'invite', 'email_change', 'invite_resent', 'switch_off', 'switch_on', 'login_change', 'login', 'logout',
        'login_failed', 'login_paused', 'password_forgot_requested', 'password_forgot_sent', 'password_forgot_unknown'] as $action) {
        expect($actions)->toContain($action);
    }
    foreach ([AccessGroupMember::class, Entry::class, PolicySignature::class, CarerLink::class, Occupancy::class, LotOwner::class] as $model) {
        expect(DB::table('audit_entries')->where('subject_type', (new $model)->getMorphClass())->exists())->toBeTrue("no entry for {$model}");
    }
    expect(DB::table('audit_entries')->where('action', 'withdraw')->where('subject_type', (new AccessGroupMember)->getMorphClass())->exists())->toBeTrue();

    // The CSV download keeps a search for a name out of its entry.
    $this->actingAs($admin)->get('/audit.csv?q=Zebedee+Quux')->assertOk();
    expect(DB::table('audit_entries')->where('action', 'download')->latest('id')->value('summary'))->toContain('q=yes');

    $secrets = ['Zebedee', 'Quux', 'zq@example.test', 'zq2@example.test', 'zq3@example.test', ZQ_IP, '0400 123 456'];
    // zq3 belongs to nobody BMS knows, so it stays in its slot when Zebedee is wiped.
    $leaks = function (string $where) use ($secrets): array {
        $secrets = $where === 'audit_personal' ? array_diff($secrets, ['zq3@example.test']) : $secrets;
        $found = [];
        foreach (DB::table($where)->get() as $row) {
            foreach ($secrets as $secret) {
                foreach ((array) $row as $column => $value) {
                    if ($where === 'audit_personal' && $column !== 'value') {
                        continue;
                    }
                    if (is_string($value) && str_contains($value, $secret)) {
                        $found[] = "{$where}.{$column} #{$row->id} has {$secret}: {$value}";
                    }
                }
            }
        }

        return $found;
    };

    expect($leaks('audit_entries'))->toBe([]);
    expect(ChainCheck::run()->intact)->toBeTrue();

    // He is named in slots only, and every slot of his is wiped with him.
    expect(DB::table('audit_personal')->where('contact_id', $zq->id)->count())->toBeGreaterThan(10);
    PersonalText::wipe($zq->id);
    expect($leaks('audit_personal'))->toBe([])
        ->and(ChainCheck::run()->intact)->toBeTrue();
});

it('names a contact being created in the entry that records the creation', function () {
    $c = Contact::factory()->withoutLogin()->create(['first_name' => 'Zebedee', 'last_name' => 'Quux']);

    $entry = AuditTrail::record('core', 'test', "{$c->auditRef()} was welcomed", $c);

    expect($entry->text())->toBe('Zebedee Quux was welcomed');

    // Inside its own created event a contact has no original values yet, only its attributes.
    $new = new Contact(['first_name' => 'Newly', 'last_name' => 'Made']);
    $new->id = $c->id + 1000;
    $entry = AuditTrail::record('core', 'test', "{$new->auditRef()} was created", $new);

    expect($entry->text())->toBe('Newly Made was created');
});

it('does not read a contact token with more than nineteen digits', function () {
    $entry = AuditTrail::record('core', 'test', 'Odd {contact:99999999999999999999} token');

    expect($entry->summary)->toBe('Odd (contact:99999999999999999999) token');
});

it('gives an email typed at log-in to the contact whose log-in it is, even when their email differs', function () {
    $c = Contact::factory()->create(['email' => 'plain@example.test']);
    DB::table('contacts')->where('id', $c->id)->update(['email' => 'other@example.test']);

    expect(AuditTrail::emailSlot('other@example.test')['email']['contact'])->toBe($c->id)
        ->and(AuditTrail::emailSlot('whoever@example.test')['email']['contact'])->toBeNull()
        ->and(AuditTrail::emailSlot('x@example.test', $c->id)['email']['contact'])->toBe($c->id);
});
