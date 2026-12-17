<?php

use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\Testing\File;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\Policy;
use Modules\Core\Models\PolicyVersion;
use Modules\Core\Modules\ModuleRegistry;
use Modules\Core\Policies\PolicyDefinition;
use Modules\Core\Policies\PolicyDrafts;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\SettingDefinition;
use Modules\Core\Settings\SettingRegistry;

beforeEach(function () {
    $this->travelTo('2026-12-12 10:00:00');
    Storage::fake('local');
    app(SettingRegistry::class)->define(
        new SettingDefinition('core.test_cap', 'core', 'Test cap', 'number', policy: 'bms-application',
            check: fn (string $v, string $from) => $v !== '' && (float) $v >= 100 ? 'The cap must be under 100.' : null),
    );
});

function pdTreasurer(): Contact
{
    return Contact::factory()->inGroup('finance-team')->create();
}

function pdSecretary(): Contact
{
    return Contact::factory()->inGroup('admin-team')->create();
}

function pdAppPolicy(): Policy
{
    return app(PolicyRegistry::class)->row('bms-application');
}

function pdFields(array $over = []): array
{
    return array_merge(['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => '2027-01-01', 'note' => 'Decision 1'], $over);
}

function pdGoodValues(array $over = []): array
{
    return array_merge(['core.groups_not_leaving' => '', 'core.leaving_grace_days' => '7', 'core.leaving_user_months' => '6', 'core.roll_keep_years' => '', 'core.test_cap' => '50', 'register.declared_stays_count' => 'at_once', 'register.stay_max_months' => '6'], $over);
}

function pdErrorsOf(Closure $do): array
{
    try {
        $do();
    } catch (ValidationException $e) {
        return $e->errors();
    }
    throw new RuntimeException('Expected a ValidationException.');
}

function pdDocPolicy(string $key = 'doc-pets'): Policy
{
    return Policy::create(['key' => $key, 'kind' => Policy::DOCUMENT, 'title' => 'Pets', 'description' => '', 'signed_by' => 'nobody']);
}

function pdDrafts(): PolicyDrafts
{
    return app(PolicyDrafts::class);
}

it('saves a draft with every value and numbers it', function () {
    $author = pdTreasurer();
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $author);

    expect($v->status)->toBe(PolicyVersion::DRAFT)->and($v->number)->toBe(1)->and($v->created_by)->toBe($author->id)
        ->and($v->values())->toBe(pdGoodValues());
});

it('refuses a draft with a missing value', function () {
    $values = pdGoodValues();
    unset($values['core.leaving_user_months']);

    expect(pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(), $values, null, pdTreasurer())))->toHaveKey('values.core.leaving_user_months');
});

it('refuses a value that fails its own check', function () {
    expect(pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(['core.test_cap' => '150']), null, pdTreasurer())))
        ->toHaveKey('values.core.test_cap');
});

function pdAcceptFirstVersion(): PolicyVersion
{
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2026-12-12']), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($v, pdSecretary());

    return $v->fresh();
}

it('refuses an in-effect date before today once a version has been accepted', function () {
    pdAcceptFirstVersion();

    $errors = pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2026-12-11']), pdGoodValues(), null, pdTreasurer()));
    expect($errors['in_effect_from'][0])->toBe('The start date must be today or later. Only the first version of a policy may start in the past.');
    expect(PolicyVersion::query()->count())->toBe(1);
});

it('lets the first version of a policy start in the past, and accepts it', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2026-01-01']), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($v, pdSecretary());

    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED)
        ->and($v->fresh()->in_effect_from->toDateString())->toBe('2026-01-01');
});

it('still counts a version as first when the only earlier one was withdrawn before it took effect', function () {
    $early = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($early, pdSecretary());
    pdDrafts()->withdraw($early->fresh(), pdTreasurer(), 'Wrong values');

    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2026-07-01', 'note' => 'Decision 2']), pdGoodValues(), null, pdTreasurer());
    expect($v->in_effect_from->toDateString())->toBe('2026-07-01');
});

it('allows an in-effect date of today', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2026-12-12']), pdGoodValues(), null, pdTreasurer());
    expect($v->in_effect_from->toDateString())->toBe('2026-12-12');
});

it('refuses a second open draft', function () {
    pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());

    expect(pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2027-02-01']), pdGoodValues(), null, pdTreasurer())))->toHaveKey('draft');
});

it('lets someone else but not the author accept', function () {
    $author = pdTreasurer();
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $author);

    expect(pdErrorsOf(fn () => pdDrafts()->accept($v, $author)))->toHaveKey('draft');
    expect($v->fresh()->status)->toBe(PolicyVersion::DRAFT);
});

it('refuses a reviewer without the right', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();

    expect(fn () => pdDrafts()->accept($v, $bookkeeper))->toThrow(AuthorizationException::class);
    expect(fn () => pdDrafts()->reject($v, $bookkeeper, 'No'))->toThrow(AuthorizationException::class);
});

it('accepts, setting the date and the reviewer', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    $reviewer = pdSecretary();
    pdDrafts()->accept($v, $reviewer);

    $v->refresh();
    expect($v->status)->toBe(PolicyVersion::ACCEPTED)->and($v->reviewed_by)->toBe($reviewer->id)->and($v->accepted_on->toDateString())->toBe('2026-12-12');
});

it('needs a reason to reject, and stores it', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    $reviewer = pdSecretary();

    expect(pdErrorsOf(fn () => pdDrafts()->reject($v, $reviewer, '  ')))->toHaveKey('reason');
    pdDrafts()->reject($v, $reviewer, 'Wrong figure');

    expect($v->fresh()->status)->toBe(PolicyVersion::REJECTED)->and($v->fresh()->status_reason)->toBe('Wrong figure');
});

it('cannot accept a later draft whose date has passed', function () {
    pdAcceptFirstVersion();
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    $this->travelTo('2027-01-02 09:00:00');

    $errors = pdErrorsOf(fn () => pdDrafts()->accept($v, pdSecretary()));
    expect($errors['draft'][0])->toBe("This draft's start date has passed. Reject it and enter a new draft with a later date.");
});

it('can still accept a first draft whose date has passed', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    $this->travelTo('2027-01-08 09:00:00');

    pdDrafts()->accept($v, pdSecretary());
    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('refuses accepting a clash of in-effect date, naming the other version', function () {
    $first = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($first, pdSecretary());
    $second = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(['core.test_cap' => '60']), null, pdTreasurer());

    $errors = pdErrorsOf(fn () => pdDrafts()->accept($second, pdSecretary()));
    expect($errors['draft'][0])->toContain('Version 1');
});

it('withdraws an accepted version before its date and refuses after', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($v, pdSecretary());

    pdDrafts()->withdraw($v, pdTreasurer(), 'Body reversed it');
    expect($v->fresh()->status)->toBe(PolicyVersion::WITHDRAWN)->and($v->fresh()->status_reason)->toBe('Body reversed it');

    $w = pdDrafts()->draft(pdAppPolicy(), pdFields(['in_effect_from' => '2027-02-01']), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($w, pdSecretary());
    $this->travelTo('2027-02-01 08:00:00');
    expect(pdErrorsOf(fn () => pdDrafts()->withdraw($w, pdTreasurer(), 'Too late')))->toHaveKey('draft');
    expect($w->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('lets only the author withdraw a draft', function () {
    $author = pdTreasurer();
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $author);

    expect(pdErrorsOf(fn () => pdDrafts()->withdraw($v, pdTreasurer(), 'Mine now')))->toHaveKey('draft');
    pdDrafts()->withdraw($v, $author, 'Changed my mind');
    expect($v->fresh()->status)->toBe(PolicyVersion::WITHDRAWN);
    // A new draft can follow.
    pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $author);
});

it('needs a file for a document policy and holds no values', function () {
    $policy = pdDocPolicy();

    expect(pdErrorsOf(fn () => pdDrafts()->draft($policy, pdFields(), [], null, pdTreasurer())))->toHaveKey('file');

    $v = pdDrafts()->draft($policy, pdFields(), ['ignored' => 'x'], UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), pdTreasurer());
    expect($v->file_path)->toStartWith('policies/doc-pets/')->toEndWith('.pdf')->and($v->values())->toBe([]);
    Storage::disk('local')->assertExists($v->file_path);
    pdDrafts()->accept($v, pdSecretary());
    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('refuses a file that is too big or not a PDF', function () {
    $policy = pdDocPolicy();

    expect(pdErrorsOf(fn () => pdDrafts()->draft($policy, pdFields(), [], UploadedFile::fake()->create('p.pdf', 21 * 1024, 'application/pdf'), pdTreasurer())))->toHaveKey('file');
    expect(pdErrorsOf(fn () => pdDrafts()->draft($policy, pdFields(), [], UploadedFile::fake()->create('p.docx', 5, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), pdTreasurer())))->toHaveKey('file');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

// The file is stored before the transaction, so no disk work holds the audit head (CLAUDE.md rule 14, #322),
// and a draft that is then refused leaves no file behind.
it('stores the file before the transaction and removes it when the draft is refused', function () {
    $policy = pdDocPolicy();
    $first = pdDrafts()->draft($policy, pdFields(), [], UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), pdTreasurer());

    expect(pdErrorsOf(fn () => pdDrafts()->draft($policy, pdFields(), [], UploadedFile::fake()->create('q.pdf', 1, 'application/pdf'), pdTreasurer())))->toHaveKey('draft')
        ->and(Storage::disk('local')->allFiles())->toBe([$first->file_path]);
});

it('lets a settings policy take an optional file', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), pdTreasurer());
    Storage::disk('local')->assertExists($v->file_path);
    expect($v->file_path)->toStartWith('policies/bms-application/');
});

it('runs the policy draft check on the whole draft', function () {
    // A registry refuses a policy declared twice (#137), so the test swaps in one whose policy has a draft check.
    $checked = new PolicyRegistry(app(ModuleRegistry::class));
    foreach (app(PolicyRegistry::class)->all() as $key => $definition) {
        $checked->declare($key !== 'bms-application' ? $definition : new PolicyDefinition(
            'bms-application', 'core', 'BMS Application Policy',
            draftCheck: fn (array $values, string $from, ?PolicyVersion $inForce, bool $isFirst) => $isFirst ? 'First must be checked.' : null,
        ));
    }
    app()->instance(PolicyRegistry::class, $checked);

    expect(pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer())))->toHaveKey('draft');
});

it('writes audit entries for the draft and its review', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    pdDrafts()->accept($v, pdSecretary());

    expect(AuditEntry::query()->where('subject_type', $v->getMorphClass())->where('subject_id', $v->id)->count())->toBe(2);
});

it('refuses a draft by someone without the right to draft', function () {
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();

    expect(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $bookkeeper))->toThrow(AuthorizationException::class);
});

it('records nothing when the file cannot be stored', function () {
    $policy = pdDocPolicy();
    $fake = UploadedFile::fake()->create('p.pdf', 1, 'application/pdf');
    $failing = new class($fake->name, $fake->tempFile) extends File
    {
        public function storeAs($path, $name = null, $options = [])
        {
            return false;
        }
    };
    $failing->size(1)->mimeType('application/pdf');

    expect(fn () => pdDrafts()->draft($policy, pdFields(), [], $failing, pdTreasurer()))
        ->toThrow(RuntimeException::class, 'could not be saved');
    expect(PolicyVersion::query()->where('policy_id', $policy->id)->count())->toBe(0);
});

it('refuses an adoption date in the future (#177)', function () {
    expect(pdErrorsOf(fn () => pdDrafts()->draft(pdAppPolicy(), pdFields(['adopted_on' => '2026-12-13']), pdGoodValues(), null, pdTreasurer())))
        ->toHaveKey('adopted_on');
});

it('accepts a first version adopted after it took effect (#177)', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(['adopted_on' => '2026-12-10', 'in_effect_from' => '2016-07-01']), pdGoodValues(), null, pdTreasurer());

    expect($v->adopted_on->toDateString())->toBe('2026-12-10');
});

it('refuses to accept a draft that lacks a setting defined since it was entered (#177)', function () {
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, pdTreasurer());
    app(SettingRegistry::class)->define(new SettingDefinition('core.test_new', 'core', 'Test new', 'text', policy: 'bms-application'));

    expect(pdErrorsOf(fn () => pdDrafts()->accept($v, pdSecretary()))['draft'][0])->toContain('Test new')
        ->and($v->fresh()->status)->toBe(PolicyVersion::DRAFT);
});

it('reads the author and reviewer of a version as whole numbers (#177)', function () {
    $author = pdTreasurer();
    $v = pdDrafts()->draft(pdAppPolicy(), pdFields(), pdGoodValues(), null, $author);
    $fresh = PolicyVersion::query()->findOrFail($v->id);

    expect($fresh->created_by)->toBe($author->id)->and($fresh->policy_id)->toBeInt()->and($fresh->number)->toBe(1);
});
