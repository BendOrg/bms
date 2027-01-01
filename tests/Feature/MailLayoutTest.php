<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Mail\Mailable;
use Modules\Core\Mail\ConfirmAdminLoginEmail;
use Modules\Core\Mail\ConfirmLoginEmail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\LoginEmailChangeAsked;
use Modules\Core\Mail\LoginEmailChanged;
use Modules\Core\Mail\LoginPaused;
use Modules\Core\Mail\LoginReinstatedElsewhere;
use Modules\Core\Mail\NightlyJobFailed;
use Modules\Core\Mail\PasswordLink;
use Modules\Core\Mail\PasswordWasSet;
use Modules\Core\Mail\RecoveryCodeUsed;
use Modules\Core\Mail\TwoStepSetUp;
use Modules\Core\Mail\TwoStepWasReset;
use Modules\Core\Models\Contact;
use Modules\WorkHours\Mail\TaskDeclined;
use Modules\WorkHours\Models\Task;

// Every mail shares one Bend layout, greeting and sign-off (#231).

uses(RefreshDatabase::class);

/** @return array<string, Mailable> */
function mlCoreMails(): array
{
    return [
        'confirm' => new ConfirmLoginEmail('Ann Made-up', 'https://bms.example.test/x', 2),
        'invitation' => new Invitation('Ann Made-up', 'Sam Secretary', 'https://bms.example.test/login'),
        'changed' => new LoginEmailChanged('Ann Made-up', 'new@example.test'),
        'changed-by-admin' => new LoginEmailChanged('Ann Made-up', 'new@example.test', reason: 'She asked at the office'),
        'confirm-admin' => new ConfirmAdminLoginEmail('Ann Made-up', 'https://bms.example.test/x', 24, 'She asked at the office'),
        'change-asked' => new LoginEmailChangeAsked('Ann Made-up', 'new@example.test', 'She asked at the office', 24),
        'reinstated' => new LoginReinstatedElsewhere('Ann Made-up', 'new@example.test', 'Sam Admin', '20 Jan 2027', 'She lost her mailbox'),
        'paused' => new LoginPaused(15),
        'nightly' => new NightlyJobFailed('bms:backup', 'testing', '2027-01-20 02:00'),
        'link' => new PasswordLink('Ann Made-up', 'https://bms.example.test/p', 24),
        'set' => new PasswordWasSet('Ann Made-up', '20 Jan 2027'),
        'recovery' => new RecoveryCodeUsed('Ann Made-up', '20 Jan 2027', 3),
        'set-up' => new TwoStepSetUp('Ann Made-up', '20 Jan 2027'),
        'reset' => new TwoStepWasReset('Ann Made-up', 'Sam Admin', '20 Jan 2027'),
    ];
}

it('brands every Core mail and gives it one greeting, a reason and one sign-off', function () {
    foreach (mlCoreMails() as $key => $mail) {
        $html = $mail->render();
        expect($html)->toContain('Bend Management System')
            ->toContain('/images/bend-logo-small.jpg')
            ->toContain('#B4530A')
            ->toContain('From the Bend Management System (BMS)')
            ->toContain('You get this email')
            ->toContain('Sent by the Bend Management System (BMS) at')
            ->not->toContain('All rights reserved')
            ->not->toContain('laravel.com', "{$key} still shows Laravel's logo")
            ->toMatch('/Hello( Ann Made-up)?,/');
    }
});

it('greets by name where the mail knows the name, and with Hello, where it does not', function () {
    expect(mlCoreMails()['set']->render())->toContain('Hello Ann Made-up,');
    expect(mlCoreMails()['paused']->render())->toContain('Hello,');
});

it('greets a work hours mail by the name of the person it is sent to', function () {
    $task = Task::factory()->create(['name' => 'Made-up weeding']);
    $convenor = Contact::factory()->create(['first_name' => 'Cora', 'last_name' => 'Convenor']);

    expect((new TaskDeclined($task))->to($convenor)->render())->toContain('Hello Cora Convenor,')
        ->toContain('From the Bend Management System (BMS)')
        ->and((new TaskDeclined($task))->render())->toContain('Hello,');
});

it('keeps a plain-text part with the same greeting, sign-off and footer', function () {
    $mail = mlCoreMails()['set'];
    $mail->assertSeeInText('Hello Ann Made-up,');
    $mail->assertSeeInText('From the Bend Management System (BMS)');
    $mail->assertSeeInText('Sent by the Bend Management System (BMS) at');
});

it('escapes a name in the greeting', function () {
    $html = (new PasswordWasSet('<b>Ann</b>', '20 Jan 2027'))->render();

    expect($html)->not->toContain('<b>Ann</b>')->toContain('&lt;b&gt;Ann&lt;/b&gt;');
});
