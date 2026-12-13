<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Audit\ChainCheck;
use Modules\Core\Audit\ChainResult;
use Modules\Core\Http\Controllers\AuditTrailController;
use Modules\Core\Models\AuditEntry;
use Modules\Core\Models\Contact;

uses(RefreshDatabase::class);

function auditViewer(string $level = 'auditors'): Contact
{
    $user = Contact::factory()->inGroup($level)->create(['first_name' => 'Vera', 'last_name' => 'Viewer', 'email' => fake()->unique()->userName().'@example.test']);
    test()->actingAs($user);

    return $user;
}

it('says the chain is intact with the count and latest fingerprint', function () {
    auditViewer();
    AuditTrail::record('core', 'test', 'One');
    $count = AuditEntry::query()->count();
    $latest = AuditEntry::query()->orderByDesc('seq')->value('row_hash');

    $this->get('/audit')->assertOk()
        ->assertSee("Chain intact ({$count} entries, latest fingerprint {$latest})", false);
});

it('says where the chain is broken after a row is tampered with', function () {
    auditViewer();
    AuditTrail::record('core', 'test', 'One');
    AuditTrail::record('core', 'test', 'Two');
    DB::table('audit_entries')->where('seq', 2)->update(['summary' => 'Changed']);

    $this->get('/audit')->assertOk()->assertSee('Chain broken at entry 2: ', false);
});

it('filters by module, words, person and date range', function () {
    $viewer = auditViewer();
    AuditTrail::record('core', 'test', '100%_sure thing');
    AuditTrail::record('core', 'test', 'Something else');
    AuditTrail::record('power', 'reading', 'Meter read');
    DB::table('audit_entries')->where('summary', 'Meter read')->update(['user_id' => null, 'happened_at' => '2020-01-05 10:00:00']);

    $this->get('/audit?module=power')->assertSee('Meter read')->assertDontSee('Something else');
    $this->get('/audit?q=100%25_sure')->assertSee('100%_sure thing', false)->assertDontSee('Something else');
    $this->get('/audit?q=100_sure')->assertDontSee('100%_sure thing', false);
    $this->get('/audit?user='.$viewer->id)->assertSee('Something else')->assertDontSee('Meter read');
    $this->get('/audit?from=2020-01-01&to=2020-01-31')->assertSee('Meter read')->assertDontSee('Something else');
    $this->get('/audit?from=2020-01-06')->assertDontSee('Meter read');
});

it('shows 50 entries per page', function () {
    auditViewer();
    for ($i = 0; $i < 55; $i++) {
        AuditTrail::record('core', 'test', "Bulk {$i}");
    }
    $this->get('/audit?q=Bulk')->assertSee('Bulk 54')->assertDontSee('Bulk 4"', false);
    expect(substr_count($this->get('/audit?q=Bulk')->getContent(), 'data-entry'))->toBe(50);
    expect(substr_count($this->get('/audit?q=Bulk&page=2')->getContent(), 'data-entry'))->toBe(5);
});

it('refuses a neighbour and sends a guest to log in', function () {
    auditViewer('residents');
    $this->get('/audit')->assertForbidden();
    $this->get('/audit.csv')->assertForbidden();
    auth()->logout();
    $this->get('/audit')->assertRedirect('/login');
});

it('lets the finance team and the auditor in', function () {
    foreach (['finance-team', 'bookkeepers', 'auditors'] as $level) {
        auditViewer($level);
        $this->get('/audit')->assertOk();
    }
});

it('downloads a CSV with the chain line, the fingerprint line and both hashes, and audits the download', function () {
    $viewer = auditViewer();
    AuditTrail::record('core', 'test', '=HYPERLINK("x")');
    AuditTrail::record('power', 'test', 'Plain');

    $response = $this->get('/audit.csv?module=core');
    $response->assertOk();
    expect($response->headers->get('content-type'))->toContain('text/csv');
    $body = $response->streamedContent();
    $lines = preg_split('/\r?\n/', trim($body));

    expect(str_getcsv($lines[0])[0])->toStartWith('Chain intact')
        ->and(str_getcsv($lines[1])[0])->toStartWith('Latest fingerprint')
        ->and($lines[2])->toBe('seq,happened_at,user,ip,module,action,subject_type,subject_id,summary,before_values,after_values,prev_hash,row_hash');
    expect($body)->toContain("'=HYPERLINK")->not->toContain('Plain');
    $first = AuditEntry::query()->where('summary', '=HYPERLINK("x")')->first();
    expect($body)->toContain($first->row_hash)->toContain($first->prev_hash)->toContain('Vera Viewer <'.$viewer->email.'>');

    $download = AuditEntry::query()->where('action', 'download')->sole();
    expect($download->module)->toBe('core')->and($download->summary)->toContain('module=core');
});

it('guards CSV values that start with a tab or carriage return', function () {
    auditViewer();
    AuditTrail::record('core', 'test', "\t=cmd");
    AuditTrail::record('core', 'test', "\r=cmd2");

    $body = $this->get('/audit.csv?q=cmd')->streamedContent();

    expect($body)->toContain("'\t=cmd")->toContain("'\r=cmd2");
});

it('says "1 entry" for a single entry and names the end of the trail for a head break', function () {
    $chain = new ChainResult(true, null, null, 1, str_repeat('a', 64));
    expect(AuditTrailController::chainLine($chain))->toStartWith('Chain intact (1 entry, latest');

    $broken = new ChainResult(false, null, 'head', 3, null);
    expect(AuditTrailController::chainLine($broken))->toStartWith('Chain broken at the end of the trail: ')->not->toContain('?');
});

it('keeps the CSV rows within the chain the stated fingerprint covers', function () {
    auditViewer();
    $body = $this->get('/audit.csv')->streamedContent();
    $lines = array_map(fn ($l) => str_getcsv($l)[0], preg_split('/\r?\n/', trim($body)));
    $stated = trim(substr($lines[1], strlen('Latest fingerprint: ')));
    $rows = array_slice($lines, 3);

    expect(end($rows))->toBeString()->and($body)->toContain($stated);
    expect(ChainCheck::contains($stated))->toBeTrue();
});

it('escapes markup in a summary on the page', function () {
    auditViewer();
    AuditTrail::record('core', 'test', '<script>alert(1)</script>');

    $this->get('/audit')->assertDontSee('<script>alert(1)</script>', false)->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false);
});

it('keeps the name and email a person had when the entry was written', function () {
    $actor = Contact::factory()->inGroup('finance-team')->create(['first_name' => 'Made-up', 'last_name' => 'Treasurer', 'email' => 'treasurer-then@example.test']);
    $this->actingAs($actor);
    $entry = AuditTrail::record('core', 'test', 'Before the rename');

    expect($entry->actorShown())->toBe('Made-up Treasurer')->and($entry->personalShown('actor_email'))->toBe('treasurer-then@example.test');

    $actor->update(['first_name' => 'Thomas', 'last_name' => 'Hardy']);
    auditViewer();

    $this->get('/audit')->assertOk()->assertSeeText('Made-up Treasurer (now Thomas Hardy)');
    expect(ChainCheck::run()->intact)->toBeTrue();
});

it('shows a name once when the person has not changed it', function () {
    $viewer = auditViewer();
    AuditTrail::record('core', 'test', 'Same name');

    $this->get('/audit')->assertOk()->assertSee('Vera Viewer')->assertDontSee('(now ');
});

it('breaks the chain when a stored name is changed', function () {
    auditViewer();
    $entry = AuditTrail::record('core', 'test', 'One');
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->where('slot', 'actor_name')->update(['value' => 'Someone Else']);

    expect(ChainCheck::run()->intact)->toBeFalse();
});

it('still checks an older entry that has no stored name', function () {
    auditViewer();
    $entry = AuditTrail::record('core', 'test', 'One');
    $seq = $entry->seq;
    // As written before names were kept: no name, no personal text beside the entry.
    DB::table('audit_personal')->where('audit_entry_id', $entry->id)->delete();
    $row = DB::table('audit_entries')->where('seq', $seq)->first();
    $hash = AuditTrail::fingerprint($row->prev_hash, $seq, $row->happened_at, (int) $row->user_id, null, $row->module, $row->action, null, null, $row->summary, null, null);
    DB::table('audit_entries')->where('seq', $seq)->update(['personal_digest' => null, 'row_hash' => $hash]);
    DB::table('audit_head')->where('id', 1)->update(['last_hash' => $hash]);

    expect(ChainCheck::run()->intact)->toBeTrue();
    $this->get('/audit')->assertOk()->assertSee('Vera Viewer');
});

it('records a self-rename under the name the person had before it', function () {
    $me = Contact::factory()->inGroup('finance-team')->create(['first_name' => 'Thomas', 'last_name' => 'Hardy', 'email' => 'hardy@example.test']);
    $this->actingAs($me);

    $me->update(['last_name' => 'Jefferson']);

    $entry = AuditEntry::query()->where('subject_id', $me->id)->where('action', 'update')->latest('seq')->first();
    expect($entry->actorShown())->toBe('Thomas Hardy')->and($entry->afterShown())->toBe(['last_name' => 'Jefferson']);

    // The next thing they do is under the new name.
    expect(AuditTrail::record('core', 'test', 'After')->actorShown())->toBe('Thomas Jefferson');
});

it('finds an entry by a name kept beside it and shows the name, not the placeholder', function () {
    auditViewer();
    $jane = Contact::factory()->create(['first_name' => 'Jane', 'last_name' => 'Zebedee']);
    AuditTrail::record('core', 'test', "{$jane->auditRef()} moved in");
    AuditTrail::record('core', 'test', 'Something else');

    $this->get('/audit?q=Zebedee')->assertOk()->assertSeeText('Jane Zebedee moved in')
        ->assertDontSee('{contact:', false)->assertDontSee('Something else');
    expect($this->get('/audit.csv?q=Zebedee')->streamedContent())->toContain('Jane Zebedee moved in');
});
