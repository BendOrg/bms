<?php

use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Models\TwoStepRecoveryCode;
use Modules\Core\Privacy\PersonalDataRegistry;
use Modules\Core\Security\SecurityConfig;
use Modules\Core\TwoStep\Authenticator;
use Modules\Core\TwoStep\RecoveryCodes;
use Modules\Core\TwoStep\TwoStepRule;
use PragmaRX\Google2FA\Google2FA;

uses(RefreshDatabase::class);

function makeLogin(?Contact $c = null, string $secret = 'JBSWY3DPEHPK3PXP'): TwoStepLogin
{
    $c ??= Contact::factory()->inGroup('auditors')->create();

    return TwoStepLogin::forceCreate(['contact_id' => $c->id, 'secret' => $secret, 'confirmed_at' => now()]);
}

it('stores the secret encrypted', function () {
    $login = makeLogin();

    expect(DB::table('two_step_logins')->value('secret'))->not->toBe('JBSWY3DPEHPK3PXP')
        ->and($login->fresh()->secret)->toBe('JBSWY3DPEHPK3PXP');
});

it('never puts the secret, a code or a hash in the audit trail', function () {
    $login = makeLogin();
    $codes = app(RecoveryCodes::class)->generate();
    app(RecoveryCodes::class)->store($login, $codes);
    app(RecoveryCodes::class)->use($login, $codes[0]);
    $login->useStep(12345);

    // Unescaped slashes: a hash or the base64 ciphertext holds "/", which json_encode would hide as "\/".
    $text = AuditEntry::all()->map(fn ($e) => $e->summary.$e->text()
        .json_encode($e->before_values, JSON_UNESCAPED_SLASHES).json_encode($e->after_values, JSON_UNESCAPED_SLASHES))->implode("\n");

    expect($text)->not->toContain('JBSWY3DPEHPK3PXP')
        ->and($text)->not->toContain((string) DB::table('two_step_logins')->value('secret'));
    foreach ($codes as $code) {
        expect($text)->not->toContain($code);
    }
    foreach (TwoStepRecoveryCode::pluck('code_hash') as $hash) {
        expect($text)->not->toContain($hash);
    }
    expect($text)->not->toContain('12345');
});

it('refuses any edit except the step, the used time and withdrawal', function () {
    $login = makeLogin();
    app(RecoveryCodes::class)->store($login, ['abcde-fghjk']);
    $code = TwoStepRecoveryCode::first();

    $login->secret = 'OTHER';
    expect(fn () => $login->save())->toThrow(LogicException::class);

    $code->code_hash = 'x';
    expect(fn () => $code->save())->toThrow(LogicException::class);
});

it('accepts the current code once and refuses it again', function () {
    $auth = app(Authenticator::class);
    $s = $auth->newSecret();
    $code = (new Google2FA)->getCurrentOtp($s);

    $step = $auth->acceptedStep($s, $code, null);

    expect($step)->toBeInt()->and($auth->acceptedStep($s, $code, $step))->toBeNull();
});

it('accepts a code typed with a space', function () {
    $auth = app(Authenticator::class);
    $s = $auth->newSecret();
    $code = (new Google2FA)->getCurrentOtp($s);

    expect($auth->acceptedStep($s, substr($code, 0, 3).' '.substr($code, 3), null))->toBeInt()
        ->and($auth->acceptedStep($s, 'abcdef', null))->toBeNull();
});

it('draws a QR code as svg', function () {
    expect(app(Authenticator::class)->qrCodeSvg('a@example.test', 'JBSWY3DPEHPK3PXP'))->toContain('<svg');
});

it('makes ten codes in the agreed shape', function () {
    $codes = app(RecoveryCodes::class)->generate();

    expect($codes)->toHaveCount(10)->and(array_unique($codes))->toHaveCount(10);
    foreach ($codes as $code) {
        expect($code)->toMatch('/^[a-hjkmnp-z2-9]{5}-[a-hjkmnp-z2-9]{5}$/');
    }
});

it('uses a recovery code once, in any case and with or without its dash', function () {
    $login = makeLogin();
    $rc = app(RecoveryCodes::class);
    $codes = $rc->generate();
    $rc->store($login, $codes);

    expect($rc->use($login, strtoupper(str_replace('-', '', $codes[0]))))->toBeTrue()
        ->and($rc->use($login, $codes[0]))->toBeFalse()
        ->and($login->codesLeft())->toBe(9);
});

it('renews codes by withdrawing the old ones', function () {
    $login = makeLogin();
    $rc = app(RecoveryCodes::class);
    $old = $rc->generate();
    $rc->store($login, $old);

    $new = $rc->renew($login, 'Codes renewed');

    expect($new)->toHaveCount(10)->and($login->codesLeft())->toBe(10)
        ->and($rc->use($login, $old[0]))->toBeFalse();
});

it('must set up when needed or once had', function () {
    $rule = app(TwoStepRule::class);
    $auditor = Contact::factory()->inGroup('auditors')->create();
    expect($rule->mustSetUp($auditor))->toBeTrue();

    $login = makeLogin($auditor);
    expect($rule->mustSetUp($auditor))->toBeFalse();

    $resident = Contact::factory()->inNoGroup()->inGroup('residents')->create();
    expect($rule->mustSetUp($resident))->toBeFalse();

    $residentLogin = makeLogin($resident);
    $residentLogin->withdraw('Reset');
    expect($rule->mustSetUp($resident))->toBeTrue();
});

it('withdraws two-step log-in when a removal ends the log-in', function () {
    $c = Contact::factory()->inGroup('auditors')->create();
    $login = makeLogin($c);
    app(RecoveryCodes::class)->store($login, app(RecoveryCodes::class)->generate());

    app(PersonalDataRegistry::class)->endOnRemoval($c, 'Removal request #1');

    expect(TwoStepLogin::currentFor($c))->toBeNull()
        ->and(TwoStepRecoveryCode::query()->current()->count())->toBe(0);
});

it('stops with a clear message when a two-step setting is missing, instead of reading 0', function () {
    expect(SecurityConfig::int('two_step_window'))->toBe(1);

    config(['bms.two_step_window' => null]);

    expect(fn () => app(Authenticator::class)->acceptedStep('JBSWY3DPEHPK3PXP', '123456', null))
        ->toThrow(RuntimeException::class, 'Config bms.two_step_window is missing.');
});

it('keeps the secret and the code hashes out of a model turned into an array', function () {
    $login = makeLogin();
    app(RecoveryCodes::class)->store($login, ['abcde-fghjk']);

    expect($login->fresh()->toArray())->not->toHaveKey('secret')
        ->and(TwoStepRecoveryCode::first()->toArray())->not->toHaveKey('code_hash');
});

it('hashes recovery codes before a transaction opens, so bcrypt never runs under the audit head lock (#170)', function () {
    $login = makeLogin();
    $outside = DB::transactionLevel();
    $levels = [];
    $real = app('hash');
    Hash::swap(new class($real, $levels) implements Hasher
    {
        public function __construct(private Hasher $real, private array &$levels) {}

        public function info($hashedValue): array
        {
            return $this->real->info($hashedValue);
        }

        public function make($value, array $options = []): string
        {
            $this->levels[] = DB::transactionLevel();

            return $this->real->make($value, $options);
        }

        public function check($value, $hashedValue, array $options = []): bool
        {
            return $this->real->check($value, $hashedValue, $options);
        }

        public function needsRehash($hashedValue, array $options = []): bool
        {
            return $this->real->needsRehash($hashedValue, $options);
        }
    });

    $codes = app(RecoveryCodes::class);
    $codes->store($login, $codes->generate());
    $renewed = $codes->renew($login, 'New recovery codes made');

    expect($levels)->not->toBeEmpty()
        ->and(array_unique($levels))->toBe([$outside])
        ->and($codes->use($login, $renewed[0]))->toBeTrue()
        ->and(TwoStepRecoveryCode::query()->current()->where('two_step_login_id', $login->id)->count())->toBe(count($renewed));
});
