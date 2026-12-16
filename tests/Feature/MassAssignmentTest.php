<?php

use App\Providers\AppServiceProvider;
use Illuminate\Database\Eloquent\MassAssignmentException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Log;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\AccessGroupAbility;
use Modules\Core\Models\AccessGroupMember;
use Modules\Core\Models\Contact;
use Modules\Core\Models\IpBlock;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Models\TwoStepRecoveryCode;
use Modules\Register\Models\Occupancy;
use Modules\WorkHours\Models\Entry;
use Modules\WorkHours\Models\Exemption;
use Modules\WorkHours\Models\Task;

/*
 * No model is fully unguarded (#151): a later fill($request->all()) must not set who approved, entered or
 * withdrew a record, nor a log-in's email or password. Outside production the models are strict.
 */

it('keeps every model guarded, with at most a short list of fillable fields', function () {
    $models = [];
    foreach (glob(base_path('modules/*/Models/*.php')) as $file) {
        $module = basename(dirname($file, 2));
        $class = "Modules\\{$module}\\Models\\".basename($file, '.php');
        if (is_subclass_of($class, Model::class) && ! (new ReflectionClass($class))->isAbstract()) {
            $models[] = new $class;
        }
    }

    expect($models)->not->toBeEmpty();
    foreach ($models as $model) {
        expect($model->getGuarded())->not->toBe([], $model::class.' is fully unguarded');
    }
});

it('does not let an email or a password be mass-assigned to a contact', function () {
    $contact = Contact::factory()->create();

    expect(fn () => $contact->fill(['email' => 'someone@example.test']))->toThrow(MassAssignmentException::class)
        ->and(fn () => $contact->fill(['password' => 'a-new-password-1']))->toThrow(MassAssignmentException::class)
        ->and($contact->isFillable('email'))->toBeFalse()
        ->and($contact->isFillable('password'))->toBeFalse();
});

it('takes no mass assignment at all on the security and work-hours records', function (string $class) {
    expect((new $class)->totallyGuarded())->toBeTrue();
})->with([
    TwoStepLogin::class, TwoStepRecoveryCode::class, IpBlock::class, AccessGroupAbility::class, AccessGroupMember::class,
    Entry::class, Exemption::class, Task::class,
]);

it('keeps who and when out of the fillable lists', function () {
    expect((new AccessGroup)->isFillable('read_only'))->toBeFalse()
        ->and((new Occupancy)->isFillable('receives_bills'))->toBeFalse()
        ->and((new Occupancy)->isFillable('withdrawn_at'))->toBeFalse();
});

it('runs the models strict outside production', function () {
    expect(Model::preventsLazyLoading())->toBeTrue()
        ->and(Model::preventsSilentlyDiscardingAttributes())->toBeTrue()
        ->and(Model::preventsAccessingMissingAttributes())->toBeTrue();
});

it('logs a lazy load on staging instead of failing the page', function () {
    $this->app->detectEnvironment(fn () => 'staging');
    (new AppServiceProvider($this->app))->boot();
    Log::spy();

    try {
        $group = AccessGroup::factory()->create();
        AccessGroup::factory()->create();
        $loaded = AccessGroup::query()->whereKey($group->id)->orWhere('id', '>', 0)->get();

        expect(fn () => $loaded->first()->abilities)->not->toThrow(Throwable::class);
        Log::shouldHaveReceived('warning')->withArgs(fn (string $m) => str_contains($m, 'Lazy load of abilities'));
    } finally {
        Model::handleLazyLoadingViolationUsing(null);
        Model::handleMissingAttributeViolationUsing(null);
        Model::handleDiscardedAttributeViolationUsing(null);
        $this->app->detectEnvironment(fn () => 'testing');
    }
});
