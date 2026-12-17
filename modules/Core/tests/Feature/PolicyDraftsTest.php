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

function treasurer(): Contact
{
    return Contact::factory()->inGroup('finance-team')->create();
}

function secretary(): Contact
{
    return Contact::factory()->inGroup('admin-team')->create();
}

function appPolicy(): Policy
{
    return app(PolicyRegistry::class)->row('bms-application');
}

function fields(array $over = []): array
{
    return array_merge(['adopted_on' => '2026-12-01', 'adopted_by' => 'CC', 'in_effect_from' => '2027-01-01', 'note' => 'Decision 1'], $over);
}

function goodValues(array $over = []): array
{
    return array_merge(['core.groups_not_leaving' => '', 'core.leaving_grace_days' => '7', 'core.leaving_user_months' => '6', 'core.roll_keep_years' => '', 'core.test_cap' => '50', 'register.stay_max_months' => '6'], $over);
}

function errorsOf(Closure $do): array
{
    try {
        $do();
    } catch (ValidationException $e) {
        return $e->errors();
    }
    throw new RuntimeException('Expected a ValidationException.');
}

function docPolicy(string $key = 'doc-pets'): Policy
{
    return Policy::create(['key' => $key, 'kind' => Policy::DOCUMENT, 'title' => 'Pets', 'description' => '', 'signed_by' => 'nobody']);
}

function drafts(): PolicyDrafts
{
    return app(PolicyDrafts::class);
}

it('saves a draft with every value and numbers it', function () {
    $author = treasurer();
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, $author);

    expect($v->status)->toBe(PolicyVersion::DRAFT)->and($v->number)->toBe(1)->and($v->created_by)->toBe($author->id)
        ->and($v->values())->toBe(goodValues());
});

it('refuses a draft with a missing value', function () {
    $values = goodValues();
    unset($values['core.leaving_user_months']);

    expect(errorsOf(fn () => drafts()->draft(appPolicy(), fields(), $values, null, treasurer())))->toHaveKey('values.core.leaving_user_months');
});

it('refuses a value that fails its own check', function () {
    expect(errorsOf(fn () => drafts()->draft(appPolicy(), fields(), goodValues(['core.test_cap' => '150']), null, treasurer())))
        ->toHaveKey('values.core.test_cap');
});

function acceptFirstVersion(): PolicyVersion
{
    $v = drafts()->draft(appPolicy(), fields(['in_effect_from' => '2026-12-12']), goodValues(), null, treasurer());
    drafts()->accept($v, secretary());

    return $v->fresh();
}

it('refuses an in-effect date before today once a version has been accepted', function () {
    acceptFirstVersion();

    $errors = errorsOf(fn () => drafts()->draft(appPolicy(), fields(['in_effect_from' => '2026-12-11']), goodValues(), null, treasurer()));
    expect($errors['in_effect_from'][0])->toBe('The start date must be today or later. Only the first version of a policy may start in the past.');
    expect(PolicyVersion::query()->count())->toBe(1);
});

it('lets the first version of a policy start in the past, and accepts it', function () {
    $v = drafts()->draft(appPolicy(), fields(['in_effect_from' => '2026-01-01']), goodValues(), null, treasurer());
    drafts()->accept($v, secretary());

    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED)
        ->and($v->fresh()->in_effect_from->toDateString())->toBe('2026-01-01');
});

it('still counts a version as first when the only earlier one was withdrawn before it took effect', function () {
    $early = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    drafts()->accept($early, secretary());
    drafts()->withdraw($early->fresh(), treasurer(), 'Wrong values');

    $v = drafts()->draft(appPolicy(), fields(['in_effect_from' => '2026-07-01', 'note' => 'Decision 2']), goodValues(), null, treasurer());
    expect($v->in_effect_from->toDateString())->toBe('2026-07-01');
});

it('allows an in-effect date of today', function () {
    $v = drafts()->draft(appPolicy(), fields(['in_effect_from' => '2026-12-12']), goodValues(), null, treasurer());
    expect($v->in_effect_from->toDateString())->toBe('2026-12-12');
});

it('refuses a second open draft', function () {
    drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());

    expect(errorsOf(fn () => drafts()->draft(appPolicy(), fields(['in_effect_from' => '2027-02-01']), goodValues(), null, treasurer())))->toHaveKey('draft');
});

it('lets someone else but not the author accept', function () {
    $author = treasurer();
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, $author);

    expect(errorsOf(fn () => drafts()->accept($v, $author)))->toHaveKey('draft');
    expect($v->fresh()->status)->toBe(PolicyVersion::DRAFT);
});

it('refuses a reviewer without the right', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();

    expect(fn () => drafts()->accept($v, $bookkeeper))->toThrow(AuthorizationException::class);
    expect(fn () => drafts()->reject($v, $bookkeeper, 'No'))->toThrow(AuthorizationException::class);
});

it('accepts, setting the date and the reviewer', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    $reviewer = secretary();
    drafts()->accept($v, $reviewer);

    $v->refresh();
    expect($v->status)->toBe(PolicyVersion::ACCEPTED)->and($v->reviewed_by)->toBe($reviewer->id)->and($v->accepted_on->toDateString())->toBe('2026-12-12');
});

it('needs a reason to reject, and stores it', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    $reviewer = secretary();

    expect(errorsOf(fn () => drafts()->reject($v, $reviewer, '  ')))->toHaveKey('reason');
    drafts()->reject($v, $reviewer, 'Wrong figure');

    expect($v->fresh()->status)->toBe(PolicyVersion::REJECTED)->and($v->fresh()->status_reason)->toBe('Wrong figure');
});

it('cannot accept a later draft whose date has passed', function () {
    acceptFirstVersion();
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    $this->travelTo('2027-01-02 09:00:00');

    $errors = errorsOf(fn () => drafts()->accept($v, secretary()));
    expect($errors['draft'][0])->toBe("This draft's start date has passed. Reject it and enter a new draft with a later date.");
});

it('can still accept a first draft whose date has passed', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    $this->travelTo('2027-01-08 09:00:00');

    drafts()->accept($v, secretary());
    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('refuses accepting a clash of in-effect date, naming the other version', function () {
    $first = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    drafts()->accept($first, secretary());
    $second = drafts()->draft(appPolicy(), fields(), goodValues(['core.test_cap' => '60']), null, treasurer());

    $errors = errorsOf(fn () => drafts()->accept($second, secretary()));
    expect($errors['draft'][0])->toContain('Version 1');
});

it('withdraws an accepted version before its date and refuses after', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    drafts()->accept($v, secretary());

    drafts()->withdraw($v, treasurer(), 'Body reversed it');
    expect($v->fresh()->status)->toBe(PolicyVersion::WITHDRAWN)->and($v->fresh()->status_reason)->toBe('Body reversed it');

    $w = drafts()->draft(appPolicy(), fields(['in_effect_from' => '2027-02-01']), goodValues(), null, treasurer());
    drafts()->accept($w, secretary());
    $this->travelTo('2027-02-01 08:00:00');
    expect(errorsOf(fn () => drafts()->withdraw($w, treasurer(), 'Too late')))->toHaveKey('draft');
    expect($w->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('lets only the author withdraw a draft', function () {
    $author = treasurer();
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, $author);

    expect(errorsOf(fn () => drafts()->withdraw($v, treasurer(), 'Mine now')))->toHaveKey('draft');
    drafts()->withdraw($v, $author, 'Changed my mind');
    expect($v->fresh()->status)->toBe(PolicyVersion::WITHDRAWN);
    // A new draft can follow.
    drafts()->draft(appPolicy(), fields(), goodValues(), null, $author);
});

it('needs a file for a document policy and holds no values', function () {
    $policy = docPolicy();

    expect(errorsOf(fn () => drafts()->draft($policy, fields(), [], null, treasurer())))->toHaveKey('file');

    $v = drafts()->draft($policy, fields(), ['ignored' => 'x'], UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), treasurer());
    expect($v->file_path)->toStartWith('policies/doc-pets/')->toEndWith('.pdf')->and($v->values())->toBe([]);
    Storage::disk('local')->assertExists($v->file_path);
    drafts()->accept($v, secretary());
    expect($v->fresh()->status)->toBe(PolicyVersion::ACCEPTED);
});

it('refuses a file that is too big or not a PDF', function () {
    $policy = docPolicy();

    expect(errorsOf(fn () => drafts()->draft($policy, fields(), [], UploadedFile::fake()->create('p.pdf', 21 * 1024, 'application/pdf'), treasurer())))->toHaveKey('file');
    expect(errorsOf(fn () => drafts()->draft($policy, fields(), [], UploadedFile::fake()->create('p.docx', 5, 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'), treasurer())))->toHaveKey('file');
    expect(Storage::disk('local')->allFiles())->toBe([]);
});

// The file is stored before the transaction, so no disk work holds the audit head (CLAUDE.md rule 14, #322),
// and a draft that is then refused leaves no file behind.
it('stores the file before the transaction and removes it when the draft is refused', function () {
    $policy = docPolicy();
    $first = drafts()->draft($policy, fields(), [], UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), treasurer());

    expect(errorsOf(fn () => drafts()->draft($policy, fields(), [], UploadedFile::fake()->create('q.pdf', 1, 'application/pdf'), treasurer())))->toHaveKey('draft')
        ->and(Storage::disk('local')->allFiles())->toBe([$first->file_path]);
});

it('lets a settings policy take an optional file', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), UploadedFile::fake()->create('p.pdf', 1, 'application/pdf'), treasurer());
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

    expect(errorsOf(fn () => drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer())))->toHaveKey('draft');
});

it('writes audit entries for the draft and its review', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    drafts()->accept($v, secretary());

    expect(AuditEntry::query()->where('subject_type', $v->getMorphClass())->where('subject_id', $v->id)->count())->toBe(2);
});

it('refuses a draft by someone without the right to draft', function () {
    $bookkeeper = Contact::factory()->inGroup('bookkeepers')->create();

    expect(fn () => drafts()->draft(appPolicy(), fields(), goodValues(), null, $bookkeeper))->toThrow(AuthorizationException::class);
});

it('records nothing when the file cannot be stored', function () {
    $policy = docPolicy();
    $fake = UploadedFile::fake()->create('p.pdf', 1, 'application/pdf');
    $failing = new class($fake->name, $fake->tempFile) extends File
    {
        public function storeAs($path, $name = null, $options = [])
        {
            return false;
        }
    };
    $failing->size(1)->mimeType('application/pdf');

    expect(fn () => drafts()->draft($policy, fields(), [], $failing, treasurer()))
        ->toThrow(RuntimeException::class, 'could not be saved');
    expect(PolicyVersion::query()->where('policy_id', $policy->id)->count())->toBe(0);
});

it('refuses an adoption date in the future (#177)', function () {
    expect(errorsOf(fn () => drafts()->draft(appPolicy(), fields(['adopted_on' => '2026-12-13']), goodValues(), null, treasurer())))
        ->toHaveKey('adopted_on');
});

it('accepts a first version adopted after it took effect (#177)', function () {
    $v = drafts()->draft(appPolicy(), fields(['adopted_on' => '2026-12-10', 'in_effect_from' => '2016-07-01']), goodValues(), null, treasurer());

    expect($v->adopted_on->toDateString())->toBe('2026-12-10');
});

it('refuses to accept a draft that lacks a setting defined since it was entered (#177)', function () {
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, treasurer());
    app(SettingRegistry::class)->define(new SettingDefinition('core.test_new', 'core', 'Test new', 'text', policy: 'bms-application'));

    expect(errorsOf(fn () => drafts()->accept($v, secretary()))['draft'][0])->toContain('Test new')
        ->and($v->fresh()->status)->toBe(PolicyVersion::DRAFT);
});

it('reads the author and reviewer of a version as whole numbers (#177)', function () {
    $author = treasurer();
    $v = drafts()->draft(appPolicy(), fields(), goodValues(), null, $author);
    $fresh = PolicyVersion::query()->findOrFail($v->id);

    expect($fresh->created_by)->toBe($author->id)->and($fresh->policy_id)->toBeInt()->and($fresh->number)->toBe(1);
});
