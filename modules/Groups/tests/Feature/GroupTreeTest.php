<?php

use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Models\AuditEntry;
use Modules\Groups\Models\Group;
use Modules\Groups\Tree\GroupTree;
use Tests\Support\GroupsFixture;

// The tree of Bend's groups: the Coordination Committee, focus groups and teams (#366).

function treeRefusal(Closure $change): array
{
    try {
        $change();
    } catch (ValidationException $e) {
        return $e->errors();
    }

    return [];
}

it('allows one committee, at the top', function () {
    $tree = app(GroupTree::class);
    $cc = $tree->add('committee', 'Coordination Committee', null);
    expect(fn () => $tree->add('committee', 'Second', null))->toThrow(ValidationException::class);
    expect(fn () => $tree->add('focus_group', 'Land', null))->toThrow(ValidationException::class);
    expect($tree->add('focus_group', 'Land', $cc->id)->parent_id)->toBe($cc->id);
    expect(treeRefusal(fn () => $tree->add('committee', 'Second', null)))->toBe(['parent_id' => ['There is already a Coordination Committee.']]);
    expect(treeRefusal(fn () => $tree->add('focus_group', 'Land', null)))->toBe(['parent_id' => ['A focus group sits under the Coordination Committee.']]);
});

it('puts teams under the committee or a focus group, and nothing under a team', function () {
    $cc = GroupsFixture::committee();
    $befg = GroupsFixture::focusGroup('Built Environment');
    $tree = app(GroupTree::class);
    $finance = $tree->add('team', 'Finance Team', $cc->id);
    $grey = $tree->add('team', 'Greywater', $befg->id);
    expect(fn () => $tree->add('team', 'Pumps', $grey->id))->toThrow(ValidationException::class);
    expect($grey->label())->toBe('Built Environment › Greywater')
        ->and($finance->label())->toBe('Coordination Committee › Finance Team')
        ->and($befg->label())->toBe('Built Environment')
        ->and($cc->label())->toBe('Coordination Committee');
    expect(treeRefusal(fn () => $tree->add('team', 'Pumps', $grey->id)))->toBe(['parent_id' => ['A team sits under the Coordination Committee or a focus group.']])
        ->and(treeRefusal(fn () => $tree->add('team', 'Loose', null)))->toHaveKey('parent_id')
        ->and(treeRefusal(fn () => $tree->add('focus_group', 'Under focus', $befg->id)))->toHaveKey('parent_id')
        ->and(Group::count())->toBe(4);
});

it('refuses a parent that is not current', function () {
    $cc = GroupsFixture::committee();
    $old = GroupsFixture::focusGroup('Old');
    $old->withdraw('Stopped');

    expect(treeRefusal(fn () => app(GroupTree::class)->add('team', 'New', $old->id)))->toBe(['parent_id' => ['Choose a current group from the list, or none.']])
        ->and(treeRefusal(fn () => app(GroupTree::class)->add('team', 'New', 999999)))->toHaveKey('parent_id');
});

it('keeps names unique side by side, and trims them', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $tree = app(GroupTree::class);

    expect(treeRefusal(fn () => $tree->add('focus_group', ' Land ', $cc->id)))->toHaveKey('name')
        ->and(treeRefusal(fn () => $tree->add('focus_group', '  ', $cc->id)))->toHaveKey('name');
    expect($tree->add('team', ' Land ', $land->id)->name)->toBe('Land');
    $other = GroupsFixture::focusGroup('Water');
    expect(treeRefusal(fn () => $tree->rename($other, 'Land')))->toHaveKey('name');
    expect($tree->rename($other, 'Water and sewage')->name)->toBe('Water and sewage');
});

it('renames a group, audited with the old and new name', function () {
    $befg = GroupsFixture::focusGroup('Built Envirnment');
    app(GroupTree::class)->rename($befg, 'Built Environment');

    expect($befg->fresh()->name)->toBe('Built Environment');
    $entry = AuditEntry::query()->where('subject_type', Group::class)->where('action', 'update')->sole();
    expect(json_encode([$entry->before_values, $entry->after_values]))->toContain('Built Envirnment')->toContain('Built Environment');
});

it('moves a team and refuses to move anything else', function () {
    $cc = GroupsFixture::committee();
    $land = GroupsFixture::focusGroup('Land');
    $water = GroupsFixture::focusGroup('Water');
    $team = GroupsFixture::team('Greywater', $land);
    $tree = app(GroupTree::class);

    $moved = $tree->move($team, $water->id);
    expect($moved->id)->toBe($team->id)->and($team->fresh()->parent_id)->toBe($water->id);
    expect($tree->move($team, $cc->id)->parent_id)->toBe($cc->id)
        ->and($team->fresh()->label())->toBe('Coordination Committee › Greywater');
    expect(AuditEntry::query()->where('subject_type', Group::class)->where('action', 'update')->count())->toBe(2);

    expect(treeRefusal(fn () => $tree->move($land, $water->id)))->toBe(['parent_id' => ['Only a team can move.']])
        ->and(treeRefusal(fn () => $tree->move($cc, $water->id)))->toBe(['parent_id' => ['Only a team can move.']])
        ->and(treeRefusal(fn () => $tree->move($team, GroupsFixture::team('Pumps', $land)->id)))->toHaveKey('parent_id');
});

it('refuses to move a team to where a team has its name', function () {
    $land = GroupsFixture::focusGroup('Land');
    $water = GroupsFixture::focusGroup('Water');
    $team = GroupsFixture::team('Pumps', $land);
    GroupsFixture::team('Pumps', $water);

    expect(treeRefusal(fn () => app(GroupTree::class)->move($team, $water->id)))->toHaveKey('name')
        ->and($team->fresh()->parent_id)->toBe($land->id);
});

it('never withdraws the committee', function () {
    $cc = GroupsFixture::committee();

    expect(treeRefusal(fn () => app(GroupTree::class)->withdraw($cc, 'Tidying', GroupsFixture::officer())))->toBe(['reason' => ['The Coordination Committee cannot be withdrawn.']])
        ->and($cc->fresh()->withdrawn_at)->toBeNull();
});

it('withdraws a group with a reason, but not while a group within it is current', function () {
    $land = GroupsFixture::focusGroup('Land');
    $team = GroupsFixture::team('Greywater', $land);
    $tree = app(GroupTree::class);

    $officer = GroupsFixture::officer();

    expect(treeRefusal(fn () => $tree->withdraw($land, 'Done', $officer)))->toHaveKey('reason');
    $tree->withdraw($team, 'Stopped', $officer);
    $tree->withdraw($land, 'Done', $officer);
    expect($team->fresh()->withdrawal_reason)->toBe('Stopped')->and($land->fresh()->withdrawn_at)->not->toBeNull();
});

it('has the database hold the one committee', function () {
    GroupsFixture::committee();

    expect(fn () => Group::factory()->create(['kind' => 'committee', 'name' => 'Another']))->toThrow(UniqueConstraintViolationException::class);
});

it('adds, moves and withdraws through the pages, and shows the tree', function () {
    $this->actingAs(GroupsFixture::officer());
    $this->get('/groups')->assertOk()->assertSee('Add the Coordination Committee')->assertDontSee('Add a focus group');

    $this->post('/groups', ['name' => 'Coordination Committee', 'kind' => 'committee'])->assertSessionHasNoErrors();
    $cc = Group::query()->sole();
    $this->post('/groups', ['name' => 'Land', 'kind' => 'focus_group', 'parent_id' => $cc->id])->assertSessionHasNoErrors();
    $this->post('/groups', ['name' => 'Water', 'kind' => 'focus_group', 'parent_id' => $cc->id])->assertSessionHasNoErrors();
    $land = Group::query()->where('name', 'Land')->sole();
    $water = Group::query()->where('name', 'Water')->sole();
    $this->post('/groups', ['name' => 'Greywater', 'kind' => 'team', 'parent_id' => $land->id])->assertSessionHasNoErrors();
    $team = Group::query()->where('name', 'Greywater')->sole();

    $this->post('/groups', ['name' => 'Second', 'kind' => 'committee'])->assertSessionHasErrors('parent_id');
    $this->get('/groups')->assertOk()->assertSee('Add a focus group')->assertSeeInOrder(['Land', 'Greywater'])->assertDontSee('Add the Coordination Committee');

    $this->get("/groups/{$team->id}")->assertOk()->assertSee('Move the team');
    $this->get("/groups/{$land->id}")->assertOk()->assertDontSee('Move the team');
    $this->post("/groups/{$team->id}/move", ['parent_id' => $water->id])->assertRedirect("/groups/{$team->id}");
    expect($team->fresh()->parent_id)->toBe($water->id);
    $this->post("/groups/{$land->id}/move", ['parent_id' => $water->id])->assertSessionHasErrors('parent_id');
    $this->post("/groups/{$team->id}/move", [])->assertSessionHasErrors('parent_id');

    $this->post("/groups/{$cc->id}/withdraw", ['reason' => 'Tidying'])->assertSessionHasErrors('reason');
    expect($cc->fresh()->withdrawn_at)->toBeNull();
    $this->get("/groups/{$cc->id}")->assertOk()->assertSee('cannot be withdrawn');
});

it('keeps the move to whoever may manage groups', function () {
    $team = GroupsFixture::team('Greywater', GroupsFixture::focusGroup('Land'));
    $water = GroupsFixture::focusGroup('Water');

    $this->actingAs(GroupsFixture::resident())->post("/groups/{$team->id}/move", ['parent_id' => $water->id])->assertForbidden();
    expect($team->fresh()->parent_id)->not->toBe($water->id);
});

it('adds focus groups and teams from buttons at the top of the list, and reopens a refused pop-up (#393)', function () {
    $cc = GroupsFixture::committee();
    GroupsFixture::focusGroup('Land');
    $this->actingAs(GroupsFixture::officer());

    $html = $this->get('/groups')->assertOk()->getContent();
    expect($html)->toContain('data-dialog-open="add-focus-group"')->toContain('data-dialog-open="add-team"')
        // The buttons come before the list, and the fields sit only in the pop-ups.
        ->and(strpos($html, 'data-dialog-open="add-team"'))->toBeLessThan(strpos($html, 'aria-label="Community groups"') ?: strpos($html, '<table'))
        ->and(Str::before($html, '<dialog id="add-focus-group"'))->not->toContain('name="name"');

    // A team with no name is refused: its pop-up opens again.
    $this->followingRedirects()->from('/groups')
        ->post('/groups', ['name' => '', 'kind' => 'team', 'parent_id' => $cc->id, 'dialog' => 'add-team'])
        ->assertOk()->assertSee('<dialog id="add-team" data-open-on-load', false);
});

it('shows the committee and each focus group as a card that folds open on its teams, named without their parent (#417)', function () {
    $cc = GroupsFixture::committee();
    GroupsFixture::team('Secretarial Duties', $cc);
    $land = GroupsFixture::focusGroup('Land');
    GroupsFixture::team('Greywater', $land);
    GroupsFixture::team('Compost', $land);
    GroupsFixture::focusGroup('Water');
    $this->actingAs(GroupsFixture::officer());

    $html = $this->get('/groups')->assertOk()
        ->assertSeeInOrder(['Coordination Committee', 'Secretarial Duties', 'Land', 'Compost', 'Greywater', 'Water'])
        ->assertSee('Open all')
        ->getContent();

    // One folded card per head, with the head's name in its summary line and its teams inside.
    expect(preg_match_all('/<details[^>]*data-section/', $html))->toBe(3)
        ->and($html)->toMatch('/<summary[^>]*>.*?Land.*?2 teams.*?<\/summary>/s')
        ->and($html)->toMatch('/<summary[^>]*>.*?Water.*?no teams.*?<\/summary>/s')
        // A team is named on its own inside its card: the card already names the group.
        ->and($html)->not->toContain('Land › Greywater')->not->toContain('Coordination Committee › Secretarial Duties')
        // Each card opens its group's page with a button.
        ->and($html)->toContain('href="/groups/'.$land->id.'"');
});
