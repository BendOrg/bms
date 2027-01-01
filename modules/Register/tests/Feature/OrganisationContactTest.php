<?php

use Illuminate\Support\Facades\Mail;
use Modules\Core\Access\LoginKind;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Mail\Invitation;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Register\Models\Household;
use Modules\Register\Models\Occupancy;
use Tests\Support\PolicyFixture;

it('names an organisation contact by organisation and person', function () {
    $contact = Contact::factory()->organisation()->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    expect($contact->name)->toBe('Made-up Trust (Jane Smith)')
        ->and($contact->isOrganisation())->toBeTrue()
        ->and($contact->login)->toBe(LoginKind::None)
        ->and(Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Smith'])->isOrganisation())->toBeFalse();
});

it('never saves an organisation contact with a log-in', function () {
    $org = Contact::factory()->organisation()->create();
    $org->login = LoginKind::User;

    expect(fn () => $org->save())->toThrow(InvalidArgumentException::class, 'An organisation contact cannot have a log-in.')
        ->and($org->fresh()->login)->toBe(LoginKind::None)
        ->and(fn () => Contact::factory()->organisation()->systemAdmin()->create())->toThrow(InvalidArgumentException::class);
});

it('refuses to invite an organisation contact, leaving it without a log-in', function () {
    Mail::fake();
    $admin = Contact::factory()->systemAdmin()->create();
    $org = Contact::factory()->organisation()->create(['email' => 'trust@example.test']);

    $this->actingAs($admin)->get("/contacts/{$org->id}")->assertOk()->assertDontSee('Give a log-in');
    $this->post("/contacts/{$org->id}/login", ['login' => 'user'])->assertSessionHasErrors(['login' => 'An organisation contact cannot have a log-in.']);

    expect(fn () => app(InviteUser::class)->giveLogin($org->fresh(), $admin))
        ->toThrow(InvalidArgumentException::class);
    $org->refresh();
    expect($org->login)->toBe(LoginKind::None)->and($org->password)->toBeNull()->and($org->invited_at)->toBeNull();
    Mail::assertNothingSent();
    Mail::assertNotSent(Invitation::class);
});

it('refuses giving an organisation contact a log-in on its page', function () {
    $admin = Contact::factory()->systemAdmin()->create();
    $org = Contact::factory()->organisation()->create();

    $this->actingAs($admin)->post("/contacts/{$org->id}/login", ['login' => 'system_admin'])
        ->assertSessionHasErrors(['login' => 'An organisation contact cannot have a log-in.']);
    expect($org->fresh()->login)->toBe(LoginKind::None);
});

it('leaves organisations out of the move-in list and refuses to move one in', function () {
    PolicyFixture::set('work-contributions', ['wh.roles_owing' => 'owner,tenant,family'], '2026-01-01');
    $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
    $household = Household::factory()->create();
    $organisation = Contact::factory()->organisation('Made-up Bench Trust')->create(['first_name' => 'Jane', 'last_name' => 'Smith']);

    $this->get("/register/households/{$household->id}/move-in")->assertOk()->assertDontSee('Smith, Jane');

    $this->post("/register/households/{$household->id}/move-in", ['contact_id' => $organisation->id, 'role' => 'owner', 'moved_in' => '2026-02-01'])
        ->assertSessionHasErrors(['contact_id' => 'An organisation cannot live on a lot. Choose a person, such as the one we write to for it.']);
    expect(Occupancy::query()->count())->toBe(0);
});

describe('a contact with a log-in becomes an organisation (#447)', function () {
    beforeEach(function () {
        Mail::fake();
        $this->admin = Contact::factory()->systemAdmin()->create();
        $this->owner = Contact::factory()->inGroup('finance-team')->create(['first_name' => 'Made-up Housing', 'last_name' => 'Madeup', 'email' => 'housing@example.test']);
        $this->form = ['organisation_name' => 'Made-up Housing', 'first_name' => 'Jo', 'last_name' => 'Madeup', 'email' => 'housing@example.test'];
    });

    it('ends the log-in in the same save and keeps the email', function () {
        $this->actingAs($this->admin)->get("/contacts/{$this->owner->id}/edit")->assertOk()->assertSee('their log-in ends when you save');
        $this->patch("/contacts/{$this->owner->id}/edit", $this->form)->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'Made-up Housing (Jo Madeup) is saved as an organisation, and its log-in has ended.');

        $owner = $this->owner->fresh();
        expect($owner->isOrganisation())->toBeTrue()
            ->and($owner->login)->toBe(LoginKind::None)
            ->and($owner->email)->toBe('housing@example.test')
            ->and($owner->accessGroups()->count())->toBe(0)
            ->and(AuditEntry::query()->where('action', 'login_change')->where('summary', 'like', '%to make the contact an organisation%')->count())->toBe(1);
        Mail::assertNothingSent();
    });

    it('takes a new email in the same save, without the steps for moving a log-in', function () {
        $this->actingAs($this->admin)->patch("/contacts/{$this->owner->id}/edit", ['email' => 'accounts@example.test'] + $this->form)->assertSessionHasNoErrors();

        expect($this->owner->fresh()->email)->toBe('accounts@example.test');
        Mail::assertNothingSent();
    });

    it('sends anyone else to a system admin', function () {
        $this->actingAs(Contact::factory()->inGroup('admin-team')->create());
        $this->get("/contacts/{$this->owner->id}/edit")->assertOk()->assertDontSee('their log-in ends when you save');
        $this->patch("/contacts/{$this->owner->id}/edit", $this->form)
            ->assertSessionHasErrors(['organisation_name' => 'This contact has a log-in, which an organisation cannot have: ask a system admin to make it an organisation, or add the organisation as a contact of its own.'])
            ->assertSessionDoesntHaveErrors('email');

        expect($this->owner->fresh()->login)->toBe(LoginKind::User);
    });

    it('refuses a system admin their own contact', function () {
        $this->actingAs($this->admin)->patch("/contacts/{$this->admin->id}/edit", ['email' => $this->admin->email] + $this->form)
            ->assertSessionHasErrors(['organisation_name' => 'You are logged in as this contact, so you cannot make it an organisation: add the organisation as a contact of its own.']);

        expect($this->admin->fresh()->login)->toBe(LoginKind::SystemAdmin);
    });

    it('keeps the log-in of someone who lives on a lot', function () {
        Occupancy::factory()->create(['contact_id' => $this->owner->id, 'role' => 'tenant', 'moved_in' => '2020-01-01']);
        $this->actingAs($this->admin)->patch("/contacts/{$this->owner->id}/edit", $this->form)->assertSessionHasErrors('organisation_name');

        expect($this->owner->fresh()->login)->toBe(LoginKind::User)->and($this->owner->fresh()->isOrganisation())->toBeFalse();
    });
});
