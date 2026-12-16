<?php

use Modules\Core\Models\Contact;
use Tests\Support\SourceScan;

/*
 * The style guide (#145): every shared component in its variants, for a system admin, never on production.
 */

it('shows every shared component to a system admin', function () {
    $html = $this->actingAs(Contact::factory()->systemAdmin()->create())->get('/styleguide')->assertOk()->getContent();

    expect($html)->toContain('Style guide')->toContain('Section heading, tone leaf')->toContain('Tile, warn');
});

it('names every shared component on the page, so a new one is added there too', function () {
    $view = (string) file_get_contents(SourceScan::root().'/modules/Core/resources/views/styleguide.blade.php');
    $missing = [];
    foreach (glob(SourceScan::root().'/resources/views/components/*.blade.php') ?: [] as $file) {
        $name = basename($file, '.blade.php');
        if (! str_contains($view, "<x-{$name}") && ! str_contains($view, "id=\"component-{$name}\"")) {
            $missing[] = $name;
        }
    }

    expect($missing)->toBe([], 'Add the component, in each of its variants, to modules/Core/resources/views/styleguide.blade.php.');
});

it('refuses someone who is not a system admin', function () {
    $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/styleguide')->assertForbidden();
});

it('sends a visitor who is not logged in to the log-in', function () {
    $this->get('/styleguide')->assertRedirect('/login');
});

it('answers 404 on production', function () {
    app()->detectEnvironment(fn () => 'production');

    $this->actingAs(Contact::factory()->systemAdmin()->create())->get('/styleguide')->assertNotFound();
});
