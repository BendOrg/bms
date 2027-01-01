<?php

// The shared Blade components the views are built from (#218), the colour roles they use (#222) and the
// table's size (#228).

use App\View\Tone;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Illuminate\View\ViewException;

function componentsRender(string $blade): string
{
    return trim(Blade::render($blade));
}

it('renders a button with an address as a link that looks like one, never a button inside a link', function () {
    $html = Blade::render('<x-button :href="\'/me\'" variant="secondary">My details</x-button>');

    expect($html)->toStartWith('<a href="/me"')->toContain('no-underline')->toContain('bg-secondary-fill')
        ->not->toContain('<button')->not->toContain('type=');
    expect(Blade::render('<x-button>Save</x-button>'))->toStartWith('<button type="submit"')->not->toContain('no-underline');
});

it('offers an outline button for a toolbar, such as Print', function () {
    $html = Blade::render('<x-button type="button" variant="outline" size="sm" data-print>Print</x-button>');

    expect($html)->toContain('type="button"')->toContain('data-print')->toContain('border-link')->toContain('text-link-hover')
        ->not->toContain('font-semibold')->not->toContain('bg-primary');
});

it('rejects an unknown button variant', function () {
    Blade::render('<x-button variant="loud">Go</x-button>');
})->throws(ViewException::class, "Unknown button variant 'loud'");

it('renders a link-looking button, or a plain link with an address', function () {
    expect(Blade::render('<x-link data-sections-toggle>Open all</x-link>'))->toStartWith('<button type="button"')->toContain('underline')->toContain('data-sections-toggle')
        ->and(Blade::render('<x-link type="submit">Send</x-link>'))->toStartWith('<button type="submit"')
        ->and(componentsRender('<x-link href="/me">Back</x-link>'))->toBe('<a href="/me">Back</a>');
});

it('draws the breadcrumb as a named nav with the pages above as links', function () {
    $html = componentsRender('<x-breadcrumb :trail="[[\'Contacts\', \'/contacts\'], [\'Ann & Co\', \'/contacts/7\']]">Edit</x-breadcrumb>');

    expect($html)->toBe('<nav aria-label="Breadcrumb" class="text-sm text-muted"><a href="/contacts">Contacts</a> › <a href="/contacts/7">Ann &amp; Co</a> › Edit</nav>');
});

it('says a list is empty as a paragraph, or in a table as a row across the columns', function () {
    expect(componentsRender('<x-empty>None yet.</x-empty>'))->toBe('<p class="text-sm text-muted">None yet.</p>')
        ->and(componentsRender('<x-empty size="base" class="max-w-3xl">None.</x-empty>'))->toBe('<p class="text-muted max-w-3xl">None.</p>')
        ->and(componentsRender('<x-empty colspan="4">No contact matches.</x-empty>'))->toBe('<tr><td colspan="4" class="text-muted">No contact matches.</td></tr>');
});

it('renders help text, form actions and form rows', function () {
    expect(componentsRender('<x-help class="mb-4">Why</x-help>'))->toBe('<p class="text-sm text-muted mb-4">Why</p>')
        ->and(componentsRender('<x-form-actions>B</x-form-actions>'))->toBe('<div class="flex gap-2">B</div>')
        ->and(componentsRender('<x-form-row>F</x-form-row>'))->toBe('<div class="flex flex-wrap items-end gap-3">F</div>')
        ->and(componentsRender('<x-form-row tight>F</x-form-row>'))->toBe('<div class="flex flex-wrap items-end gap-2">F</div>');
});

it('puts a checkbox class on its label and every other attribute on the input', function () {
    $html = Blade::render('<x-checkbox name="groups[]" value="2" :checked="true" class="text-sm">Gardening</x-checkbox>');

    expect($html)->toMatch('/^<label class="flex items-center gap-2 text-sm"><input type="checkbox" name="groups\[\]" value="2" checked="checked"> Gardening<\/label>$/');
    expect(Blade::render('<x-checkbox name="a" :checked="false">A</x-checkbox>'))->not->toContain('checked');
    expect(Blade::render('<x-radio name="mode" value="add">Add</x-radio>'))->toContain('<input type="radio" name="mode" value="add">');
});

it('draws a fieldset box with its legend, stacked unless told not to', function () {
    $stacked = Blade::render('<x-fieldset legend="The person">F</x-fieldset>');
    $loose = Blade::render('<x-fieldset legend="Other" :stack="false">F</x-fieldset>');

    expect($stacked)->toContain('flex flex-col')->toContain('gap-2')->toContain('<legend class="px-1 text-sm font-semibold text-heading">The person</legend>')
        ->and(Blade::render('<x-fieldset legend="L" gap="1">F</x-fieldset>'))->toContain('gap-1')->not->toContain('gap-2')
        ->and($loose)->not->toContain('flex-col')->not->toContain('gap-');
});

it('shows a figure on a card in two sizes', function () {
    $lg = Blade::render('<x-stat tone="amber" label="Hours short">12</x-stat>');
    $md = Blade::render('<x-stat label="Hours owed" size="md">600</x-stat>');

    expect($lg)->toContain('tone-amber tone-edge')->toContain('min-w-0')->toContain('<p class="text-lg text-muted">Hours short</p>')->toContain('@container')->toContain('15cqi')
        ->and($md)->toContain('tone-teal tone-edge')->toContain('<p class="text-sm text-muted">Hours owed</p>')->toContain('<p class="text-[clamp(1.25rem,15cqi,1.875rem)] leading-tight font-bold tabular-nums">600</p>');
});

it('gives a card title its level', function () {
    expect(componentsRender('<x-card-title class="mb-4">Log-in</x-card-title>'))->toBe('<h2 class="text-lg font-semibold text-heading mb-4">Log-in</h2>')
        ->and(Blade::render('<x-card-title level="3">Part</x-card-title>'))->toStartWith('<h3 ');
});

it('draws the icons and refuses an unknown one', function () {
    expect(Blade::render('<x-icon name="chevron-down" class="size-4" />'))->toContain('class="size-4"')->toContain('aria-hidden="true"')->toContain('<path');
    Blade::render('<x-icon name="unicorn" />');
})->throws(ViewException::class, "Unknown icon 'unicorn'");

it('keeps the tone map in one place, for cards, headings and tiles', function () {
    expect(Tone::top('leaf'))->toBe('tone-leaf tone-edge')
        ->and(Tone::dot('orange'))->toBe('tone-orange bg-tone')
        ->and(Blade::render('<x-card tone="orange">A</x-card>'))->toContain('tone-orange tone-edge')
        ->and(Blade::render('<x-section-heading tone="teal">A</x-section-heading>'))->toContain('tone-teal bg-tone')
        ->and(Blade::render('<x-tile tone="amber">3</x-tile>'))->toContain('tone-amber tone-edge tone-wash');

    Tone::dot('purple');
})->throws(InvalidArgumentException::class, "Unknown tone 'purple'");

it('opens a dialog again when its own error bag has errors', function () {
    request()->setLaravelSession(session()->driver());
    session()->flashInput(['dialog' => 'agent-1']);
    view()->share('errors', (new ViewErrorBag)->put('agent', new MessageBag(['agency' => 'Choose one'])));

    expect(Blade::render('<x-dialog id="agent-1" title="Agent" bag="agent">F</x-dialog>'))->toContain('data-open-on-load')
        ->and(Blade::render('<x-dialog id="agent-1" title="Agent">F</x-dialog>'))->not->toContain('data-open-on-load')
        ->and(Blade::render('<x-dialog id="agent-2" title="Agent" bag="agent">F</x-dialog>'))->not->toContain('data-open-on-load');
});

it('makes a table larger with size lg and keeps the page classes on the wrapper', function () {
    $html = Blade::render('<x-table class="max-w-2xl" size="lg" caption="Hours by group"><thead><tr><th>Group</th></tr></thead><tbody><tr><td>A</td></tr></tbody><tfoot><tr><td>Total</td></tr></tfoot></x-table>');

    expect($html)->toMatch('/<div [^>]*class="[^"]*max-w-2xl[^"]*"/')
        ->toContain('<table class="data-table data-table-lg"><caption')
        ->toContain('Hours by group</caption>')
        ->and(Blade::render('<x-table label="Rows"><tbody></tbody></x-table>'))->toContain('<table class="data-table">');
});

it('rejects an unknown table size', function () {
    Blade::render('<x-table size="huge" label="Rows"><tbody></tbody></x-table>');
})->throws(ViewException::class, "Unknown table size 'huge'");

it('styles the table, its large size and its total line in the Tailwind entry point', function () {
    $css = file_get_contents(base_path('resources/css/app.css'));

    expect($css)->toContain('@utility data-table {')->toContain('@utility data-table-lg {')->toContain('& tfoot td {');
});

/**
 * Every Blade view outside the components, and every front-end script, relative to the project root (#222).
 *
 * @return list<string>
 */
function componentsPageFiles(): array
{
    $root = base_path();
    $files = [];
    foreach (array_merge([$root.'/resources/views', $root.'/resources/ts'], glob($root.'/modules/*/resources/{views,ts}', GLOB_BRACE | GLOB_ONLYDIR)) as $dir) {
        if (! is_dir($dir)) {
            continue;
        }
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)) as $file) {
            $name = str_replace($root.'/', '', $file->getPathname());
            if (preg_match('/\.(blade\.php|ts)$/', $name) && ! str_contains($name, '/components/')) {
                $files[] = $name;
            }
        }
    }
    sort($files);

    return $files;
}

// #222: pages and scripts colour by role (text-muted, bg-header, border-danger ...), never by palette name, so a
// role is changed in app.css once. The components and app.css map roles to the palette; the paper sheet is
// printed in black and grey, and mail has its own look. bg-bend-stripe is a utility, not a colour.
it('keeps palette colours, hand-made button links and the page width out of the pages and scripts', function () {
    $palette = 'bend-(?!stripe\b)[a-z-]+|(?:red|orange|amber|yellow|lime|green|emerald|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose|slate|gray|zinc|neutral|stone)-\d+';
    $utility = '(?:text|bg|border(?:-[trblxy])?|outline|ring|divide|from|via|to|fill|stroke|decoration|shadow|accent|caret|placeholder)';

    $offending = [];
    foreach (componentsPageFiles() as $name) {
        if (str_contains($name, 'paper/print.blade.php') || str_contains($name, '/mail/')) {
            continue;
        }
        $text = file_get_contents(base_path($name));
        if (preg_match_all("/(?<![\\w-])(?:[a-z0-9\\/-]+:)*{$utility}-(?:{$palette})(?:\\/\\d+)?|max-w-\\[1180px\\]|<a\\b[^>]*>\\s*<x-button/", $text, $m)) {
            $offending[] = $name.': '.implode(' ', array_unique($m[0]));
        }
    }

    expect(componentsPageFiles())->toContain('resources/ts/app.ts')->toContain('resources/views/layouts/app.blade.php')
        ->and($offending)->toBe([]);
});

// #218: what a component draws is not written out by hand on a page, so a new module copies the component.
it('keeps hand-made form rows, help lines, headings, struck cells, arrow links and fieldsets out of the pages', function () {
    $patterns = [
        'form row' => '/\bflex flex-wrap items-end gap-[23]\b/',
        'help line' => '/class="[^"]*(?<![\w-])text-sm text-muted(?![\w-])/',
        'heading' => '/<h[2-4]\b/',
        'struck' => '/\bline-through\b/',
        'arrow link' => '/&larr;|&rarr;|\x{2190}|\x{2192}/u',
        'fieldset' => '/<fieldset\b/',
    ];

    $offending = [];
    foreach (componentsPageFiles() as $name) {
        if (! str_ends_with($name, '.blade.php') || str_contains($name, 'paper/print.blade.php') || str_contains($name, '/mail/')) {
            continue;
        }
        $text = file_get_contents(base_path($name));
        foreach ($patterns as $what => $pattern) {
            if (preg_match($pattern, $text)) {
                $offending[] = "{$name}: {$what}";
            }
        }
    }

    expect($offending)->toBe([]);
});

it('renders help as a list or inside a line, and a form row as the form itself', function () {
    expect(componentsRender('<x-help as="span" class="block">Why</x-help>'))->toBe('<span class="text-sm text-muted block">Why</span>')
        ->and(componentsRender('<x-help as="ul">L</x-help>'))->toBe('<ul class="text-sm text-muted">L</ul>')
        ->and(componentsRender('<x-form-row as="form" tight method="POST" action="/x">F</x-form-row>'))
        ->toBe('<form class="flex flex-wrap items-end gap-2" method="POST" action="/x">F</form>');

    expect(fn () => Blade::render('<x-help as="h2">No</x-help>'))->toThrow(ViewException::class, "Unknown help element 'h2'")
        ->and(fn () => Blade::render('<x-form-row as="section">No</x-form-row>'))->toThrow(ViewException::class, "Unknown form row element 'section'");
});

it('draws a heading at its level, size and colour', function () {
    expect(componentsRender('<x-heading>A</x-heading>'))->toBe('<h2 class="text-lg font-semibold text-heading">A</h2>')
        ->and(componentsRender('<x-heading level="3" size="caps" colour="muted" class="mb-2">A</x-heading>'))
        ->toBe('<h3 class="text-sm font-semibold uppercase tracking-wide text-muted mb-2">A</h3>')
        ->and(componentsRender('<x-heading level="4" size="base" colour="body">A</x-heading>'))->toBe('<h4 class="text-base font-semibold">A</h4>')
        ->and(componentsRender('<x-heading size="2xl" id="h">A</x-heading>'))->toBe('<h2 class="text-2xl font-bold text-heading" id="h">A</h2>');

    expect(fn () => Blade::render('<x-heading level="5">A</x-heading>'))->toThrow(ViewException::class, "Unknown heading level '5'")
        ->and(fn () => Blade::render('<x-heading size="huge">A</x-heading>'))->toThrow(ViewException::class, "Unknown heading size 'huge'")
        ->and(fn () => Blade::render('<x-heading colour="red">A</x-heading>'))->toThrow(ViewException::class, "Unknown heading colour 'red'");
});

it('strikes a withdrawn cell or row through, and leaves a current one alone', function () {
    expect(componentsRender('<x-struck :when="true" class="tabular-nums">3</x-struck>'))->toBe('<td class="line-through tabular-nums">3</td>')
        ->and(componentsRender('<x-struck :when="false">3</x-struck>'))->not->toContain('line-through')->toStartWith('<td')
        ->and(componentsRender('<x-struck as="tr" :when="true" data-movement><td>3</td></x-struck>'))
        ->toBe('<tr class="line-through text-muted" data-movement="data-movement"><td>3</td></tr>');
});

it('draws a way back and a way on as buttons with their arrows (#417)', function () {
    $back = componentsRender('<x-back-link href="/up">Overview</x-back-link>');
    $on = componentsRender('<x-next-link href="/on">July</x-next-link>');

    expect($back)->toStartWith('<a href="/up"')->toContain('inline-flex')->toContain('bg-secondary-fill')->toEndWith('>&larr; Overview</a>')
        ->and($on)->toStartWith('<a href="/on"')->toContain('inline-flex')->toEndWith('>July &rarr;</a>');
});

it('puts a page heading\'s second line under it, read as one heading (#417)', function () {
    expect(componentsRender('<x-page-heading sub="Jan 2027 – Jun 2027">Tasks this period</x-page-heading>'))
        ->toContain('Tasks this period<span class="sr-only">:</span> <span class="block text-xl font-semibold">Jan 2027 – Jun 2027</span></h1>');
});

it('draws a fieldset with no box, its legend styled by the page', function () {
    $html = Blade::render('<x-fieldset legend="Groups" :box="false" :gap="1" legend-class="font-semibold" class="text-sm">F</x-fieldset>');

    expect($html)->toContain('<fieldset class="flex flex-col gap-1 text-sm">')->toContain('<legend class="font-semibold">Groups</legend>')
        ->not->toContain('border');
});

// #332: a table is a named region, so a screen reader can tell several apart. The component refuses a table
// without a name; this finds one on a page that no test renders.
it('names every table in the views', function () {
    $root = base_path();
    $files = array_merge(
        glob($root.'/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
        glob($root.'/modules/*/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
    );

    $unnamed = [];
    foreach ($files as $file) {
        preg_match_all('/<x-table\b[^>]*>/', file_get_contents($file), $tags);
        foreach ($tags[0] as $tag) {
            if (! preg_match('/\s:?(?:label|labelledby|caption)=/', $tag)) {
                $unnamed[] = str_replace($root.'/', '', $file).': '.$tag;
            }
        }
    }

    expect($unnamed)->toBe([]);
});
