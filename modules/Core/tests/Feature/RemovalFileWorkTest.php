<?php

use Carbon\CarbonImmutable;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Modules\Core\Models\Contact;
use Modules\Core\Models\RemovalRequest;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Privacy\Removals;
use Modules\WorkHours\Models\PaperSheet;
use Tests\Support\PolicyFixture;

// Rule 14: no file work inside an audited transaction, as the trail's head stays locked until it commits (#322).

beforeEach(function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 10:00', 'Australia/Sydney'));
    PolicyFixture::accept('bms-application', ['core.leaving_user_months' => '3', 'core.groups_not_leaving' => '', 'core.roll_keep_years' => '7'], '2016-07-01');
    Storage::fake('local');
});

/** Swaps in a registry that notes the transaction level each time it is asked to wipe files. */
function fileWipeSpy(): object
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

function confirmedRemovalOf(Contact $person): RemovalRequest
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
    $spy = fileWipeSpy();
    $outside = DB::transactionLevel();

    $request = confirmedRemovalOf($person);

    expect($spy->levels)->toBe([$outside])
        ->and($request->confirmed_at)->not->toBeNull()
        ->and($sheet->fresh()->scan_path)->toBeNull();
    Storage::disk('local')->assertMissing('paper/scan.pdf');
});

it('wipes no file when the confirmation is refused', function () {
    $person = Contact::factory()->create();
    $spy = fileWipeSpy();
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
    $request = confirmedRemovalOf($person);
    // A file left after the confirmation (one that would not delete then) is still the person's.
    Storage::disk('local')->put('paper/late.pdf', 'x');
    PaperSheet::factory()->create(['contact_id' => $person->id, 'scan_path' => 'paper/late.pdf']);

    $this->artisan('core:finish-removals')->assertExitCode(0);

    Storage::disk('local')->assertMissing('paper/late.pdf');
    expect(PaperSheet::query()->where('contact_id', $person->id)->whereNotNull('scan_path')->exists())->toBeFalse()
        ->and($request->status)->toBeIn([RemovalRequest::WAITING, RemovalRequest::DONE]);
});
