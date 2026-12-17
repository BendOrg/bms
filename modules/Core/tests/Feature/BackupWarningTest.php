<?php

use Modules\Core\Access\StarterGroups;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Console\BackupOverdue;
use Modules\Core\Models\Contact;

beforeEach(fn () => StarterGroups::ensureAll());

const BACKUP_WARNING = 'No backup has succeeded in the last';

it('warns on every Admin page when no backup has succeeded within backup_warn_after_hours', function (string $page) {
    config(['bms.backup_warn_after_hours' => 36]);
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    // Never a backup at all.
    $this->get($page)->assertOk()->assertSee(BACKUP_WARNING)->assertSee('36 hours');

    $this->travel(-37)->hours();
    AuditTrail::record('core', 'backup', 'Database backup bms-old.sql.gz written (10 bytes)');
    $this->travelBack();
    $this->get($page)->assertOk()->assertSee(BACKUP_WARNING);

    // A failed backup since does not count.
    AuditTrail::record('core', 'backup_failed', 'Backup failed: disk full. The log has the details.');
    $this->get($page)->assertOk()->assertSee(BACKUP_WARNING);

    $this->travel(-35)->hours();
    AuditTrail::record('core', 'backup', 'Database backup bms-new.sql.gz written (10 bytes)');
    $this->travelBack();
    $this->get($page)->assertOk()->assertDontSee(BACKUP_WARNING);
})->with(['/policies', '/audit', '/modules', '/ip-blocks', '/access-groups', '/removals', '/owner-changes']);

it('takes the threshold from config', function () {
    config(['bms.backup_warn_after_hours' => 12]);
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->travel(-13)->hours();
    AuditTrail::record('core', 'backup', 'Database backup bms-old.sql.gz written (10 bytes)');
    $this->travelBack();

    $this->get('/audit')->assertOk()->assertSee(BACKUP_WARNING)->assertSee('12 hours');
});

it('stops with a clear message when the threshold is missing', function () {
    config(['bms.backup_warn_after_hours' => null]);

    expect(fn () => BackupOverdue::check())->toThrow(RuntimeException::class, 'bms.backup_warn_after_hours');
});

it('does not show the warning outside the Admin pages', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    $this->get('/me')->assertOk()->assertDontSee(BACKUP_WARNING);
});

it('counts only nightly backups: a pre-deploy backup does not silence the warning (#336)', function () {
    config(['bms.backup_warn_after_hours' => 36]);
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create());

    AuditTrail::record('core', 'backup_pre_deploy', 'Pre-deploy database backup bms-predeploy-new.sql.gz written (10 bytes)');

    $this->get('/audit')->assertOk()->assertSee(BACKUP_WARNING);
});
