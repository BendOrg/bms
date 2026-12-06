<?php

use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

$matrix = [
    'manage-logins' => ['treasurer', 'secretary'],
    'manage-settings' => ['treasurer'],
    'view-audit' => ['treasurer', 'bookkeeper', 'auditor'],
    'view-settings' => ['treasurer', 'bookkeeper', 'auditor'],
];

it('has the eight levels, None and Former resident, with labels', function () {
    expect(array_map(fn ($l) => $l->value, AccessLevel::cases()))->toBe([
        'treasurer', 'bookkeeper', 'secretary', 'convenor', 'neighbour', 'house_sitter', 'auditor', 'sapphs_keeper', 'none', 'former_resident',
    ]);
    expect(AccessLevel::logins())->not->toContain(AccessLevel::None)->toHaveCount(9);
    expect(AccessLevel::invitable())->not->toContain(AccessLevel::FormerResident)->toHaveCount(8);
    foreach (AccessLevel::cases() as $level) {
        expect($level->label())->not->toBe('');
    }
});

it('makes a factory contact an active neighbour', function () {
    $user = Contact::factory()->create();

    expect($user->access_level)->toBe(AccessLevel::Neighbour)
        ->and($user->active)->toBeTrue();
});

it('audits user creation without the password', function () {
    $user = Contact::factory()->create();
    $entry = AuditEntry::query()->latest('seq')->first();

    expect($entry->module)->toBe('core')
        ->and(json_encode($entry->after_values))->not->toContain('password')
        ->and(json_encode($entry->after_values))->not->toContain('remember_token');
});

it('never writes a password hash into the audit trail', function () {
    $user = Contact::factory()->create();
    $user->password = 'a-long-enough-pass';
    $user->save();
    $hash = $user->fresh()->password;

    expect($hash)->not->toBe('');
    foreach (AuditEntry::query()->get() as $entry) {
        expect(json_encode($entry->toArray()))->not->toContain($hash);
    }
});

foreach ($matrix as $gate => $allowed) {
    foreach (AccessLevel::cases() as $level) {
        $should = in_array($level->value, $allowed, true);
        it("gate {$gate} ".($should ? 'allows' : 'refuses')." {$level->value}", function () use ($gate, $level, $should) {
            $user = Contact::factory()->level($level)->create();

            expect(Gate::forUser($user)->allows($gate))->toBe($should);
        });
    }
}

foreach (AccessLevel::cases() as $level) {
    $should = in_array($level->value, ['treasurer', 'secretary'], true);
    it("gate change-level for {$level->value} on someone else is ".($should ? 'allowed' : 'refused'), function () use ($level, $should) {
        $actor = Contact::factory()->level($level)->create();
        $target = Contact::factory()->create();

        expect(Gate::forUser($actor)->allows('change-level', $target))->toBe($should);
    });
}

it('never lets anyone change their own level', function (AccessLevel $level) {
    $user = Contact::factory()->level($level)->create();

    expect(Gate::forUser($user)->allows('change-level', $user))->toBeFalse();
})->with([AccessLevel::Treasurer, AccessLevel::Secretary]);

it('does not make access_level mass assignable', function () {
    $user = Contact::factory()->create();
    $user->update(['access_level' => 'treasurer']);

    expect($user->fresh()->access_level)->toBe(AccessLevel::Neighbour);
});

describe('auditor is read only', function () {
    beforeEach(function () {
        $this->writes = 0;
        Route::middleware('web')->group(function () {
            Route::get('/_t/thing', fn () => 'ok');
            Route::post('/_t/thing', fn () => tap('done', fn () => $GLOBALS['writes'] = ($GLOBALS['writes'] ?? 0) + 1));
            Route::put('/_t/thing', fn () => tap('done', fn () => $GLOBALS['writes'] = ($GLOBALS['writes'] ?? 0) + 1));
            Route::patch('/_t/thing', fn () => tap('done', fn () => $GLOBALS['writes'] = ($GLOBALS['writes'] ?? 0) + 1));
            Route::delete('/_t/thing', fn () => tap('done', fn () => $GLOBALS['writes'] = ($GLOBALS['writes'] ?? 0) + 1));
        });
        $GLOBALS['writes'] = 0;
        $this->withoutMiddleware(PreventRequestForgery::class);
    });

    it('refuses every write method with 403 and runs nothing', function (string $method) {
        $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();

        $this->actingAs($auditor)->call($method, '/_t/thing')->assertForbidden();

        expect($GLOBALS['writes'])->toBe(0);
    })->with(['POST', 'PUT', 'PATCH', 'DELETE']);

    it('lets the auditor read', function () {
        $auditor = Contact::factory()->level(AccessLevel::Auditor)->create();

        $this->actingAs($auditor)->get('/_t/thing')->assertOk();
    });

    it('does not block a neighbour writing', function () {
        $neighbour = Contact::factory()->level(AccessLevel::Neighbour)->create();

        $this->actingAs($neighbour)->post('/_t/thing')->assertOk();
        expect($GLOBALS['writes'])->toBe(1);
    });
});
