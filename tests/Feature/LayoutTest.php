<?php

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\ViewException;
use Modules\Core\Models\Contact;

it('shows the Contacts menu link to those who see contacts, and no Log-ins link', function (string $level, bool $sees) {
    $response = $this->actingAs(Contact::factory()->inGroup($level)->create())->get('/')->assertOk();

    $sees ? $response->assertSee('href="/contacts"', false) : $response->assertDontSee('href="/contacts"', false);
    $response->assertDontSee('href="/logins"', false);
})->with([
    'treasurer' => ['finance-team', true],
    'secretary' => ['admin-team', true],
    'auditor' => ['auditors', true],
    'bookkeeper' => ['bookkeepers', true],
    'convenor' => ['convenors', false],
    'neighbour' => ['residents', false],
]);

it('marks the current page link in the menu', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();

    $html = $this->actingAs($user)->get("/contacts/{$user->id}")->assertOk()->getContent();

    expect($html)->toMatch('/<a href="\/contacts"[^>]*data-current="true"/')
        ->and($html)->not->toMatch('/<a href="\/audit"[^>]*data-current="true"/');
});

it('shows the audit trail line in the footer', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertSee('Every change is kept in the audit trail');
});

it('shows the test-site line only on staging', function () {
    $user = Contact::factory()->create();

    $this->actingAs($user)->get('/')->assertDontSee('Test site with made-up data');

    $this->app['env'] = 'staging';
    $this->actingAs($user)->get('/')->assertSee('Test site with made-up data');
});

it('renders the button, tile and table components', function () {
    $html = Blade::render(<<<'BLADE'
        <x-button variant="secondary">Save it</x-button>
        <x-tile tone="teal" href="/x" label="Residents">12</x-tile>
        <x-table label="Letters"><thead><tr><th>A</th></tr></thead><tbody><tr><td>b</td></tr></tbody></x-table>
        <x-card tone="amber">Card body</x-card>
        <x-badge kind="signed">Signed</x-badge>
        <x-flash>Saved</x-flash>
        <x-page-heading>Title</x-page-heading>
        <x-section-heading tone="leaf">Part</x-section-heading>
    BLADE);

    expect($html)->toContain('Save it')->toContain('Residents')->toContain('>12<')
        ->toContain('<table')->toContain('Card body')->toContain('Signed')->toContain('Saved')->toContain('Title')->toContain('Part');
});

it('gives the button a compact size without a conflicting base padding', function () {
    $sm = Blade::render('<x-button size="sm">Go</x-button>');
    $md = Blade::render('<x-button>Go</x-button>');

    expect($sm)->toContain('px-2 py-1')->not->toContain('px-3')->not->toContain('py-1.5')
        ->and($md)->toContain('px-3 py-1.5')->not->toContain('px-2 py-1');
});

it('rejects an unknown button size', function () {
    Blade::render('<x-button size="huge">Go</x-button>');
})->throws(ViewException::class, "Unknown button size 'huge'");

it('gives the card a padding option without a conflicting base padding', function () {
    $sm = Blade::render('<x-card padding="sm">A</x-card>');
    $md = Blade::render('<x-card>A</x-card>');

    expect($sm)->toContain('p-3')->not->toContain('p-4')
        ->and($md)->toContain('p-4')->not->toContain('p-3');
});

it('rejects an unknown card padding', function () {
    Blade::render('<x-card padding="huge">A</x-card>');
})->throws(ViewException::class, "Unknown card padding 'huge'");

it('renders a warn flash distinct from the status flash', function () {
    $status = Blade::render('<x-flash>Saved</x-flash>');
    $warn = Blade::render('<x-flash warn>Careful</x-flash>');

    expect($status)->toContain('bg-bend-butter')->not->toContain('bg-bend-peach')
        ->and($warn)->toContain('bg-bend-peach')->toContain('border-bend-orange-bright')->not->toContain('bg-bend-butter');
});

it('renders the flash as a div that can hold a list, with a role that fits its kind', function () {
    $status = Blade::render('<x-flash>Saved</x-flash>');
    $warn = Blade::render('<x-flash warn>Careful</x-flash>');
    $error = Blade::render('<x-flash kind="error"><ul><li>One</li></ul></x-flash>');
    $chosen = Blade::render('<x-flash warn role="alert">Only one admin</x-flash>');

    expect($status)->toStartWith('<div')->toContain('role="status"')
        ->and($warn)->toStartWith('<div')->not->toContain('role=')
        ->and($error)->toContain('role="alert"')->toContain('border-danger')->toMatch('/<div[^>]*>\s*<ul><li>One<\/li><\/ul>\s*<\/div>/')
        ->and($chosen)->toContain('role="alert"')->and(substr_count($chosen, 'role='))->toBe(1);
});

it('shows the session status, the warning and the form errors once through x-flash-messages', function () {
    session()->flash('status', 'All saved');
    session()->flash('warning', 'Mind the gap');
    session()->flash('errors', (new ViewErrorBag)->put('default', new MessageBag(['name' => 'Name is missing', 'email' => 'Email is wrong'])));

    $html = Blade::render('<x-flash-messages />');
    expect($html)->toContain('All saved')->toContain('Mind the gap')
        ->toMatch('/role="alert"[^>]*>\s*<ul[^>]*><li>Name is missing<\/li><li>Email is wrong<\/li><\/ul>/');

    expect(Blade::render('<x-flash-messages except="email" />'))->toContain('Name is missing')->not->toContain('Email is wrong')->not->toContain('<ul');
    expect(Blade::render('<x-flash-messages inline />'))->toContain('All saved')->not->toContain('Name is missing');
});

// #217: the layout shows a redirect's messages once on every page; no page writes its own status block.
it('shows a redirect status and warning once on any page', function (string $page) {
    $user = Contact::factory()->inGroup('finance-team')->create();

    $html = $this->actingAs($user)->withSession(['status' => 'All saved here', 'warning' => 'Mind the gap here'])
        ->get(str_replace('{me}', (string) $user->id, $page))->assertOk()->getContent();

    expect(substr_count($html, 'All saved here'))->toBe(1)
        ->and(substr_count($html, 'Mind the gap here'))->toBe(1);
})->with([
    'home' => '/',
    'contacts' => '/contacts',
    'a contact' => '/contacts/{me}',
    'my details' => '/me',
    'work hours tasks' => '/work-hours/tasks',
    'policies' => '/policies',
]);

it('shows a refused form\'s errors at the top of the page it goes back to', function () {
    $user = Contact::factory()->inGroup('finance-team')->create();

    $html = $this->actingAs($user)->from('/work-hours/tasks')->followingRedirects()
        ->post('/work-hours/projects', ['group_id' => 0, 'name' => 'Made-up project'])->assertOk()->getContent();

    expect($html)->toMatch('/<div role="alert"[^>]*>Pick one of the groups\.<\/div>/');
});

it('leaves the session messages to the layout, not to each view', function () {
    $root = base_path();
    $files = array_merge(
        glob($root.'/resources/views/{,*/}*.blade.php', GLOB_BRACE),
        glob($root.'/modules/*/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
    );

    $byHand = [];
    foreach ($files as $file) {
        $name = str_replace($root.'/', '', $file);
        // The two layouts show them: the main one, and the one of the log-in and password pages (#432). The
        // style guide shows the component itself.
        if (str_contains($name, 'components/flash-messages') || str_contains($name, 'layouts/app') || str_contains($name, 'layouts/guest') || str_contains($name, 'styleguide')) {
            continue;
        }
        if (preg_match("/session\\(['\"](?:status|warning)|<x-flash-messages\\b/", file_get_contents($file))) {
            $byHand[] = $name;
        }
    }

    expect($byHand)->toBe([]);
});

it('renders the field with label, field classes and error', function () {
    $html = Blade::render('<x-field label="Name" name="name" value="Ann" error="Too short" />');

    expect($html)->toContain('Name')->toContain('name="name"')->toContain('value="Ann"')
        ->toContain('rounded-lg border bg-surface px-2 py-1 text-base')->toContain('Too short');

    expect(Blade::render('<x-field type="select" name="x"><option>a</option></x-field>'))->toContain('<select')->toContain('<option>a</option>');
    expect(Blade::render('<x-field type="textarea" name="x">hi</x-field>'))->toContain('<textarea')->toContain('hi</textarea>');
});

it('offers the bare input, select and textarea the field wraps', function () {
    expect(Blade::render('<x-input name="a" value="1" />'))->toContain('<input type="text" name="a"')->toContain('value="1"')->toContain('border-field-border')
        ->and(Blade::render('<x-input name="a" invalid />'))->toContain('border-danger')->not->toContain('border-field-border')
        ->and(Blade::render('<x-select name="b"><option>x</option></x-select>'))->toContain('<select name="b"')->toContain('<option>x</option></select>')
        ->and(Blade::render('<x-textarea name="c" rows="2">hi</x-textarea>'))->toContain('<textarea name="c"')->toContain('rows="2"')->toContain('>hi</textarea>');
});

it('ties the label, note, help and error to the field and marks an invalid field', function () {
    $html = Blade::render('<x-field label="Reason" name="reason" error="Say why" personal-note help="One line" />');

    expect($html)->toMatch('/<label for="(field-[a-z0-9]+)">Reason<\/label>/');
    preg_match('/<label for="(field-[a-z0-9]+)">/', $html, $m);
    $id = $m[1];

    expect($html)->toContain('id="'.$id.'"')
        ->toContain('aria-describedby="'.$id.'-hint '.$id.'-help '.$id.'-error"')
        ->toContain('aria-invalid="true"')
        ->toContain('id="'.$id.'-hint"')
        ->toContain('<span id="'.$id.'-help" class="text-xs text-muted">One line</span>')
        ->toContain('<span id="'.$id.'-error"')
        ->toContain('border-danger')->not->toContain('border-field-border')
        // The error and hint sit outside the label, so they are not part of the field's name.
        ->not->toMatch('/<label[^>]*>[^<]*<span/');
});

// #215: a required field is marked in its label; the control's required attribute tells a screen reader.
it('marks a required field in its label, and not an optional one', function () {
    $required = Blade::render('<x-field label="Name" name="name" required />');
    $chosen = Blade::render('<x-field label="Name" name="name" :required="true" />');
    $notRequired = Blade::render('<x-field label="Name" name="name" :required="false" />');

    expect($required)->toMatch('/<label for="field-[a-z0-9]+">Name <span class="text-danger" aria-hidden="true">\*<\/span><\/label>/')
        ->toContain(' required')
        ->and($chosen)->toContain('aria-hidden="true">*</span>')
        ->and($notRequired)->not->toContain('aria-hidden="true">*</span>')
        ->and(Blade::render('<x-field label="Phone" name="phone" optional />'))->not->toContain('*</span>');
});

// #349: a field needed only in some cases has a mark of its own, the * with when it is needed. The browser cannot
// check it, so it carries no required attribute; a screen reader hears the words, not the *.
it('marks a field needed only in some cases with the * and when it is needed', function () {
    $html = Blade::render('<x-field label="Expected end" name="expected_until" needed="for a visitor or house-sitter" />');

    expect($html)->toMatch('/<label for="field-[a-z0-9]+">Expected end <span class="text-danger" aria-hidden="true">\\*<\\/span> <span class="text-muted">\\(needed for a visitor or house-sitter\\)<\\/span><\\/label>/')
        ->not->toContain(' required');
});

it('makes a button tall enough to tap on a touch screen', function () {
    expect(Blade::render('<x-button>Save</x-button>'))->toContain('pointer-coarse:min-h-11')
        ->and(Blade::render('<x-button size="sm" :href="\'/x\'">Open</x-button>'))->toContain('pointer-coarse:min-h-11');
});

// #219: every form control goes through <x-field> or <x-input>, so it gets the border, the size and the error.
it('keeps raw form controls out of the views', function () {
    $root = base_path();
    $files = array_merge(
        glob($root.'/resources/views/{,*/}*.blade.php', GLOB_BRACE),
        glob($root.'/modules/*/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
    );
    // A display-only tick that shows whether a group holds an ability; it is never sent.
    $allowed = ['modules/Core/resources/views/access-groups/show.blade.php' => 1];

    $raw = [];
    foreach ($files as $file) {
        $name = str_replace($root.'/', '', $file);
        if (str_starts_with($name, 'resources/views/components/')) {
            continue;
        }
        preg_match_all('/<(?:input|select|textarea)\b(?![^>]*type="hidden")/', file_get_contents($file), $found);
        if (count($found[0]) > ($allowed[$name] ?? 0)) {
            $raw[] = $name;
        }
    }

    expect($raw)->toBe([]);
});

it('shows the personal-data note only when asked, whatever the field is called', function () {
    $note = "Don't name people here";

    expect(Blade::render('<x-field label="Reason" name="reason" />'))->not->toContain($note)
        ->and(Blade::render('<x-field label="Comment" name="comment" personal-note />'))->toContain($note);
});

it('takes the error from the form errors and the value from the old input', function () {
    $errors = (new ViewErrorBag)
        ->put('default', new MessageBag(['name' => 'Name is missing', 'values.rate' => 'Rate is wrong']))
        ->put('agent', new MessageBag(['name' => 'Agent name is missing']));
    view()->share('errors', $errors);
    request()->setLaravelSession(session()->driver());
    session()->flashInput(['name' => 'Typed', 'values' => ['rate' => '12']]);

    expect(Blade::render('<x-field label="Name" name="name" value="Saved" />'))->toContain('Name is missing')->toContain('value="Typed"')->toContain('aria-invalid="true"')
        ->and(Blade::render('<x-field label="Rate" name="values[rate]" />'))->toContain('Rate is wrong')->toContain('value="12"')
        ->and(Blade::render('<x-field label="Name" name="name" bag="agent" />'))->toContain('Agent name is missing')->not->toContain('Name is missing')
        // An error or value the caller gives wins, null included: a page with two forms decides itself.
        ->and(Blade::render('<x-field label="Name" name="name" :error="null" value="Saved" :old="false" />'))->not->toContain('missing')->toContain('value="Saved"')->not->toContain('aria-invalid')
        ->and(Blade::render('<x-field label="Notes" name="name" type="textarea" />'))->toContain('>Typed</textarea>')
        ->and(Blade::render('<x-field label="Password" name="name" type="password" />'))->not->toContain('value=');

    // A field whose form did not come back keeps its own value and shows no error; one whose form did takes both.
    expect(Blade::render('<x-field label="Name" name="name" value="Saved" :returned="false" />'))->toContain('value="Saved"')->not->toContain('missing')->not->toContain('aria-invalid')
        ->and(Blade::render('<x-field label="Name" name="name" value="Saved" bag="agent" :returned="true" />'))->toContain('value="Typed"')->toContain('Agent name is missing')
        ->and(Blade::render('<x-field label="Notes" name="name" type="textarea" value="Saved" :returned="false" />'))->toContain('>Saved</textarea>');
});

it('leaves a valid field without aria-invalid, keeps a chosen id and an own describedby, and says optional', function () {
    $html = Blade::render('<x-field label="Phone" name="phone" id="the-phone" aria-describedby="phone-note" optional />');

    expect($html)->toContain('<label for="the-phone">Phone <span class="text-muted">(optional)</span></label>')
        ->toContain('id="the-phone"')
        ->toContain('aria-describedby="phone-note"')
        ->toContain('border-field-border')
        ->toContain('pointer-coarse:min-h-11')
        ->not->toContain('aria-invalid');
});

it('puts the table caller classes on the wrapper', function () {
    $html = Blade::render('<x-table class="mt-3" label="Rows"><tbody></tbody></x-table>');

    expect($html)->toMatch('/^\s*<div [^>]*class="[^"]*mt-3[^"]*"[^>]*>\s*<table class="(?![^"]*mt-3)/s');
});

it('gives the table header cells a scope, names an empty one, and lets the scrolling wrapper take focus', function () {
    $html = Blade::render(<<<'BLADE'
        <x-table label="Members"><thead><tr><th>Name</th><th class="w-8">Since</th><th scope="colgroup">Kept</th><th></th></tr></thead>
        <tbody><tr><th>Ann</th><td>2020</td></tr></tbody></x-table>
    BLADE);

    expect($html)->toContain('<th scope="col">Name</th>')
        ->toContain('<th scope="col" class="w-8">Since</th>')
        ->toContain('<th scope="colgroup">Kept</th>')
        ->toContain('<th scope="col"><span class="sr-only">Actions</span></th>')
        ->toContain('<th scope="row">Ann</th>')
        ->toMatch('/<div [^>]*role="region"[^>]*>/')
        ->toContain('tabindex="0"')
        ->toContain('aria-label="Members"')
        ->toContain('data-table-scroll')
        ->not->toContain('<thead scope');
});

// #332: a region called "Table" on every table told a screen reader nothing, and on a page with several tables
// it heard several of them. Every table is named after what it holds: its heading, its caption or a label.
it('names the table region after its heading, its caption or its label', function () {
    $byHeading = Blade::render('<x-table labelledby="blocked-heading"><tbody></tbody></x-table>');
    $byCaption = Blade::render('<x-table caption="Hours by group"><tbody></tbody></x-table>');

    expect($byHeading)->toContain('aria-labelledby="blocked-heading"')->not->toContain('aria-label=')
        ->and($byCaption)->toContain('aria-label="Hours by group"')
        ->and($byHeading.$byCaption)->not->toContain('"Table"');
});

it('refuses a table without a name', function () {
    Blade::render('<x-table><tbody></tbody></x-table>');
})->throws(ViewException::class, 'A table needs a name');

it('renders the collapsible section heading as a real heading', function () {
    $h2 = Blade::render("<x-collapsible-section>\n<x-slot name=\"heading\">Members</x-slot>\nBody\n</x-collapsible-section>");
    $h3 = Blade::render("<x-collapsible-section level=\"3\">\n<x-slot name=\"heading\">Rename</x-slot>\nBody\n</x-collapsible-section>");

    expect($h2)->toMatch('/<summary[^>]*>.*<h2 class="[^"]*">Members<\/h2>.*<\/summary>/s')
        ->and($h3)->toContain('>Rename</h3>');
});

it('offers a skip link to the page content', function () {
    $this->actingAs(Contact::factory()->create())->get('/')->assertOk()
        ->assertSee('<a href="#main"', false)
        ->assertSee('<main id="main"', false);
    $this->get('/login')->assertOk()->assertSee('<a href="#main"', false)->assertSee('<main id="main"', false);
});

it('shares one head with a site suffix on the title, a theme colour and an icon', function () {
    $app = $this->actingAs(Contact::factory()->create())->get('/me')->assertOk()->getContent();
    $guest = $this->get('/login')->assertOk()->getContent();

    foreach ([$app, $guest] as $html) {
        expect($html)->toContain('<meta name="theme-color"')
            ->toContain('<link rel="icon" href="/images/bend-logo-small.jpg"')
            ->toMatch('/<title>[^<]+ · Bend BMS<\/title>/');
    }
});

it('puts the Turnstile script at the end of the body through the scripts stack', function () {
    $html = $this->get('/login')->assertOk()->getContent();

    expect(substr_count($html, 'turnstile/v0/api.js'))->toBe(1)
        ->and(strpos($html, 'turnstile/v0/api.js'))->toBeGreaterThan(strpos($html, '</main>'));
});

it('folds the menu behind a toggle on a phone that works as a link without JavaScript', function () {
    $html = $this->actingAs(Contact::factory()->inGroup('finance-team')->create())->get('/')->assertOk()->getContent();

    expect($html)->toMatch('/<a href="#site-nav" data-nav-toggle aria-controls="site-nav"/')
        ->toMatch('/<div id="site-nav" class="[^"]*max-md:hidden[^"]*max-md:target:flex[^"]*md:contents/')
        ->toContain('data-menu-panel');
});

it('draws the optional breadcrumb, heading and actions slots', function () {
    $html = Blade::render(<<<'BLADE'
        @extends('layouts.app')
        @section('breadcrumb')<a href="/register">Register</a> › Lot 4 @endsection
        @section('heading', 'Lot 4')
        @section('actions')<a href="/x" class="no-underline">Edit</a>@endsection
        @section('content')<p>Body</p>@endsection
    BLADE);

    expect($html)->toMatch('/<nav aria-label="Breadcrumb"[^>]*><a href="\/register">Register<\/a>/')
        ->toMatch('/<h1[^>]*>Lot 4<\/h1>\s*<div[^>]*>\s*<a href="\/x"/')
        ->toContain('<p>Body</p>');

    $plain = Blade::render("@extends('layouts.app')\n@section('content')<p>Body</p>@endsection");
    expect($plain)->not->toContain('Breadcrumb')->not->toContain('<h1');
});

// #385: every pop-up opens from a button, so the page shows buttons and never a row of links that open forms.
it('opens every pop-up from a button', function () {
    $root = base_path();
    $files = array_merge(
        glob($root.'/resources/views/{,*/}*.blade.php', GLOB_BRACE),
        glob($root.'/modules/*/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
    );
    // The styleguide shows the link variant the component still offers.
    $allowed = ['modules/Core/resources/views/styleguide.blade.php' => 1];

    $links = [];
    foreach ($files as $file) {
        $name = str_replace($root.'/', '', $file);
        // A tag sits on one line; its values may hold "->", so read to the line's end and look for the bare flag.
        preg_match_all('/<x-dialog\b.*$/m', file_get_contents($file), $found);
        $byLink = array_filter($found[0], fn (string $tag) => preg_match('/\sbutton(?=[\s>]|$)/', $tag) !== 1);
        if (count($byLink) > ($allowed[$name] ?? 0)) {
            $links[] = $name;
        }
    }

    expect($links)->toBe([]);
});
