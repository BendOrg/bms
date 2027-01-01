<?php

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\Register\Models\Lot;
use Modules\Register\Models\LotOwner;
use Modules\WorkHours\Models\PaperSheet;
use Tests\Support\PolicyFixture;
use Tests\Support\RemovalFixture;

// Rule 14: no file work inside an audited transaction, as the trail's head stays locked until it commits (#322).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
    Storage::fake('local');
});

/** Swaps in a registry that notes the transaction level each time it is asked to wipe files. */
function rfwFileWipeSpy(): object
{
    $real = app(PersonalDataRegistry::class);
    $spy = new class(app(ModuleRegistry::class), $real) extends PersonalDataRegistry
    {
        /** @var list<int> */
        public array $levels = [];

        public function __construct(ModuleRegistry $modules, private readonly PersonalDataRegistry $real)
        {
            parent::__construct($modules);
        }

        public function all(): array
        {
            return $this->real->all();
        }

        public function wipeFiles(Contact $c): int
        {
            $this->levels[] = DB::transactionLevel();

            return parent::wipeFiles($c);
        }
    };
    app()->instance(PersonalDataRegistry::class, $spy);
    app()->forgetInstance(Removals::class);

    return $spy;
}

function rfwConfirmedRemovalOf(Contact $person): RemovalRequest
{
    $removals = app(Removals::class);
    $officer = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($officer);
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, $officer);
    $confirmer = Contact::factory()->inGroup('admin-team')->create();
    test()->actingAs($confirmer);
    $removals->confirm($request, $confirmer);

    return $request->fresh();
}

it('wipes the person\'s files after the confirmation commits, outside any transaction', function () {
    $person = Contact::factory()->create();
    Storage::disk('local')->put('paper/scan.pdf', 'x');
    $sheet = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/scan.pdf']);
    $spy = rfwFileWipeSpy();
    $outside = DB::transactionLevel();

    $request = rfwConfirmedRemovalOf($person);

    expect($spy->levels)->toBe([$outside])
        ->and($request->confirmed_at)->not->toBeNull()
        ->and($sheet->fresh()->scan_path)->toBeNull();
    Storage::disk('local')->assertMissing('paper/scan.pdf');
});

it('wipes no file when the confirmation is refused', function () {
    $person = Contact::factory()->create();
    $spy = rfwFileWipeSpy();
    $removals = app(Removals::class);
    $officer = Contact::factory()->inGroup('admin-team')->create();
    $this->actingAs($officer);
    $request = $removals->ask($person, $person, 'on_page');
    $removals->prepare($request, $officer);

    expect(fn () => $removals->confirm($request, $officer))->toThrow(AuthorizationException::class)
        ->and($spy->levels)->toBe([]);
});

it('tries again each night to wipe the files of a confirmed removal that a file stopped', function () {
    $person = Contact::factory()->create();
    $request = rfwConfirmedRemovalOf($person);
    // A file left after the confirmation (one that would not delete then) is still the person's.
    Storage::disk('local')->put('paper/late.pdf', 'x');
    PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/late.pdf']);

    $this->artisan('core:finish-removals')->assertExitCode(0);

    Storage::disk('local')->assertMissing('paper/late.pdf');
    expect(PaperSheet::query()->where('contact_id', $person->id)->whereNotNull('scan_path')->exists())->toBeFalse()
        ->and($request->status)->toBeIn([RemovalRequest::WAITING, RemovalRequest::DONE]);
});

// The files go after the confirmation commits, outside the audited transaction (#322): a file that will not
// delete keeps its path and says so, the confirmation stands, and core:finish-removals tries again each night.
it('keeps the confirmation and the path of a file that will not delete, for the nightly job to try again', function () {
    Storage::fake('local');
    $person = RemovalFixture::person();
    Storage::disk('local')->put('paper/stuck.pdf', 'x');
    $sheet = PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/stuck.pdf']);
    $request = RemovalFixture::prepared($person);
    Storage::shouldReceive('disk')->with('local')->andReturn(new class
    {
        public function exists(string $p): bool
        {
            return true;
        }

        public function delete(string $p): bool
        {
            return false;
        }
    });

    expect(fn () => RemovalFixture::confirm($request))->toThrow(RuntimeException::class);

    expect($request->fresh()->confirmed_by)->not->toBeNull()
        ->and($person->fresh()->phone)->toBeNull()
        ->and($sheet->fresh()->scan_path)->toBe('paper/stuck.pdf')
        ->and(AuditEntry::query()->where('action', 'confirm')->count())->toBe(1);
});

it('does not offer a person whose removal is waiting, and refuses them in a form', function () {
    $waiting = Contact::factory()->create(['first_name' => 'Wanda', 'last_name' => 'Waite']);
    RemovalFixture::request($waiting, 'waiting');
    $fine = Contact::factory()->create(['first_name' => 'Fiona', 'last_name' => 'Fine']);
    foreach ([$waiting, $fine] as $owner) {
        LotOwner::factory()->create(['lot_id' => Lot::factory()->create()->id, 'contact_id' => $owner->id, 'owned_from' => '2015-01-01']);
    }
    $admin = Contact::factory()->inGroup('admin-team', 'finance-team')->create();

    $this->actingAs($admin)->get('/work-hours/exemptions')->assertOk()->assertSee('Fiona')->assertDontSee('Wanda');
    $this->post('/work-hours/exemptions', ['contact_id' => $waiting->id, 'from' => '2027-01-01', 'to' => '', 'share' => '0.5', 'decision_ref' => 'CC 3 Mar 2027'])
        ->assertSessionHasErrors(['contact_id' => 'Pick a person from the list.']);
    $cared = Contact::factory()->create();
    $this->post("/contacts/{$cared->id}/carers", ['carer_contact_id' => $waiting->id, 'from' => '2027-01-01'])->assertSessionHasErrors('carer_contact_id');
    expect($fine->id)->toBeInt();
});
