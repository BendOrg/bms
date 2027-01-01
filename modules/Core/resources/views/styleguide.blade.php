@extends('layouts.app')
@section('title', 'Style guide')
@section('content')
    {{-- Every shared component (resources/views/components) in each of its variants (#145). A new component, or a
         new variant, is added here too: StyleguideTest fails when a component is missing. Made-up text only. --}}
    <x-breadcrumb :trail="[['Home', '/']]">Style guide</x-breadcrumb>
    <x-page-heading>Style guide</x-page-heading>
    <x-help class="mb-6">The shared components, each in every variant. A module's own components are written as &lt;x-&lt;key&gt;::name&gt; and live in its resources/views/components folder. This page is never on the live site.</x-help>

    <section id="component-page-heading">
        <x-section-heading>page-heading, section-heading, heading, help</x-section-heading>
        <x-page-heading>A page heading</x-page-heading>
        <x-page-heading sub="Jan 2027 – Jun 2027">A page heading with a second line</x-page-heading>
        @foreach (['orange', 'teal', 'amber', 'leaf'] as $tone)
            <x-section-heading :tone="$tone">Section heading, tone {{ $tone }}</x-section-heading>
        @endforeach
        <x-heading>A heading (h2, size lg)</x-heading>
        <x-heading level="3" size="base">A heading (h3, size base)</x-heading>
        <x-heading level="3" size="caps">A heading (h3, size caps)</x-heading>
        <x-heading level="4" size="caps" colour="muted">A heading (h4, caps, muted)</x-heading>
        <x-heading size="base" colour="body">A heading (size base, body colour)</x-heading>
        <x-heading size="2xl">A heading (size 2xl)</x-heading>
        <x-help>A quiet line of help under a heading.</x-help>
        <p>A line of text <x-help as="span">with a note in it (as span)</x-help></p>
        <x-help as="ul" class="list-disc pl-5"><li>Help as a list</li><li>Its second point</li></x-help>
    </section>

    <section id="component-breadcrumb">
        <x-section-heading>breadcrumb, back-link, next-link</x-section-heading>
        <x-breadcrumb :trail="[['Register', '#'], ['Lot 12', '#']]">Household 12a</x-breadcrumb>
        <p class="mt-2 flex flex-wrap gap-3 text-sm"><x-back-link href="#">The page above, or the period before</x-back-link> <x-next-link href="#">The period after</x-next-link></p>
    </section>

    <section id="component-badge">
        <x-section-heading>badge</x-section-heading>
        <div class="flex flex-wrap gap-2">
            <x-badge kind="muted">muted</x-badge>
            <x-badge kind="signed">signed</x-badge>
            <x-badge kind="warn">warn</x-badge>
        </div>
    </section>

    <section id="component-button">
        <x-section-heading>button, link, print-button</x-section-heading>
        @foreach (['lg', 'md', 'sm'] as $size)
            <div class="mb-3 flex flex-wrap items-center gap-2">
                @foreach (['primary', 'secondary', 'danger', 'outline'] as $variant)
                    <x-button type="button" :variant="$variant" :size="$size">{{ ucfirst($variant) }} {{ $size }}</x-button>
                @endforeach
                <x-button href="#" :size="$size">A link that looks like a button</x-button>
            </div>
        @endforeach
        <div class="flex flex-wrap items-center gap-4">
            <x-link href="#">A plain link</x-link>
            <x-link>A button that reads as a link</x-link>
            <x-print-button />
        </div>
    </section>

    <section id="component-card">
        <x-section-heading>card, card-title, stat, tile, action-tile, pill-select, fact, todo-line, waiting-line, checklist-line</x-section-heading>
        <div class="mb-4 grid gap-4 sm:grid-cols-2">
            @foreach (['teal', 'orange', 'amber', 'leaf'] as $tone)
                <x-card :tone="$tone">
                    <x-card-title>Card, tone {{ $tone }}</x-card-title>
                    <x-help class="mt-1">Padding md (the default).</x-help>
                </x-card>
            @endforeach
            <x-card padding="sm">
                <x-card-title :level="3">Card title as h3, padding sm</x-card-title>
            </x-card>
        </div>
        <div class="mb-4 grid gap-4 sm:grid-cols-3">
            <x-stat label="Stat, size lg" tone="teal">128</x-stat>
            <x-stat label="Stat, size md" tone="amber" size="md">42.5</x-stat>
            <x-stat label="Stat, tone leaf" tone="leaf" size="md">7</x-stat>
        </div>
        <x-pie-chart class="mb-4" label="Pie chart, four parts" unit=" h" :slices="\App\View\PieChart::slices([['label' => 'Land', 'value' => 72.75], ['label' => 'Social', 'value' => 37.5], ['label' => 'Built Environment', 'value' => 21.5], ['label' => 'Coordination Committee', 'value' => 89.75]])" />
        <div class="mb-4 flex flex-wrap gap-3">
            <x-tile label="Tile, cycling tone">12</x-tile>
            <x-tile label="Tile, cycling tone">34</x-tile>
            <x-tile label="Tile, cycling tone">56</x-tile>
            <x-tile label="Tile, tone leaf" tone="leaf">7</x-tile>
            <x-tile label="Tile, warn" warn>3</x-tile>
            <x-tile label="Tile, a link" href="#">9</x-tile>
        </div>
        <div class="mb-4 grid max-w-3xl grid-cols-2 gap-3 sm:grid-cols-4">
            <x-action-tile href="#" tone="orange" icon="plus" note="Action tile, tone orange">Record</x-action-tile>
            <x-action-tile href="#" tone="teal" icon="list" note="Action tile, tone teal">List</x-action-tile>
            <x-action-tile href="#" tone="amber" icon="board" note="Action tile, tone amber">Board</x-action-tile>
            <x-action-tile href="#" tone="leaf" icon="printer">No note, tone leaf</x-action-tile>
        </div>
        <div class="mb-4 flex flex-wrap gap-2">
            @foreach (['teal', 'orange', 'amber', 'leaf'] as $tone)
                <x-pill-select name="pill-{{ $tone }}" label="Pill select, tone {{ $tone }}" :tone="$tone"><option>Pill select, tone {{ $tone }}</option></x-pill-select>
            @endforeach
        </div>
        <x-card>
            <dl class="divide-y divide-divider">
                <x-fact label="A fact">Its value</x-fact>
                <x-fact label="With actions">
                    Another value
                    <x-slot:actions><x-link class="text-sm">Change</x-link></x-slot:actions>
                </x-fact>
            </dl>
        </x-card>
        <div class="grid gap-4 sm:grid-cols-2">
            <x-card tone="teal">
                <x-card-title>To-do lines (home page)</x-card-title>
                <ul class="mt-2 space-y-1">
                    <x-todo-line href="#">Answer a question about your hours.</x-todo-line>
                    <x-todo-line href="#">A second to-do line.</x-todo-line>
                </ul>
            </x-card>
            <x-card tone="amber">
                <x-card-title>Checklist lines (home page)</x-card-title>
                <ul class="mt-2 space-y-2">
                    <x-checklist-line href="#">Something still to set.</x-checklist-line>
                    <x-checklist-line href="#" done>Something already set.</x-checklist-line>
                </ul>
            </x-card>
            <x-card tone="amber">
                <x-card-title>Waiting lines (home page)</x-card-title>
                <ul class="mt-2 space-y-1">
                    <x-waiting-line href="#" :count="2">Tasks to approve</x-waiting-line>
                    <x-waiting-line href="#" :count="14">Paper sheets to enter</x-waiting-line>
                </ul>
            </x-card>
        </div>
    </section>

    <section id="component-flash">
        <x-section-heading>flash, flash-messages</x-section-heading>
        <x-flash>Status (the default): saved.</x-flash>
        <x-flash kind="warn">Warn: a standing notice on the page.</x-flash>
        <x-flash kind="error">Error: what stopped a save.</x-flash>
        <x-help>flash-messages shows the session's status, warning and errors after a redirect; there are none here. The layout shows it once on every page, above the page's content; a page never adds its own.</x-help>
        <x-flash-messages />
    </section>

    <section id="component-empty">
        <x-section-heading>empty, table, struck</x-section-heading>
        <x-empty>Nothing to show yet (size sm, the default).</x-empty>
        <x-empty size="base">Nothing to show yet (size base).</x-empty>
        @foreach (['sm', 'lg'] as $size)
            <x-table class="mt-3" :label="'Table, size '.$size" :caption="'Table, size '.$size" :size="$size">
                <thead><tr><th>Lot</th><th>Hours</th><th></th></tr></thead>
                <tbody>
                    <tr><td>Lot 1</td><td>@hours(12.5)</td><td><x-link class="text-sm">Show</x-link></td></tr>
                    <tr><td>Lot 2</td><td>@hours(4)</td><td><x-link class="text-sm">Show</x-link></td></tr>
                    <tr><x-struck :when="true">Lot 3 (struck cell)</x-struck><x-struck :when="true">@hours(2)</x-struck><td>Withdrawn</td></tr>
                    <x-struck as="tr" :when="true"><td>Lot 4 (struck row)</td><td>@hours(1)</td><td></td></x-struck>
                    <x-empty colspan="3">A table's empty row.</x-empty>
                </tbody>
                <tfoot><tr><th>Total</th><td>@hours(16.5)</td><td></td></tr></tfoot>
            </x-table>
        @endforeach
    </section>

    <section id="component-field">
        <x-section-heading>field, input, select, textarea, checkbox, radio, fieldset, form-row, form-actions</x-section-heading>
        <div class="flex max-w-xl flex-col gap-4">
            <x-field name="styleguide_text" label="A text field" help="A short line of help." :old="false" />
            <x-field name="styleguide_required" label="A required field" required :old="false" />
            <x-field name="styleguide_optional" label="An optional field" optional :old="false" />
            <x-field name="styleguide_needed" label="A field needed only in some cases" needed="for a new person" :old="false" />
            <x-field name="styleguide_error" label="A field with an error" :error="'Give a whole number.'" value="abc" :old="false" />
            <x-field name="styleguide_note" label="A personal note" personal-note :old="false" />
            <x-field name="styleguide_select" type="select" label="A select" :old="false">
                <option>One</option>
                <option>Two</option>
            </x-field>
            <x-field name="styleguide_area" type="textarea" label="A textarea" :old="false">Some text.</x-field>
            <x-form-row>
                <x-field name="styleguide_from" type="date" label="From" :old="false" />
                <x-field name="styleguide_to" type="date" label="To" :old="false" />
                <x-button type="button">Show</x-button>
            </x-form-row>
            <x-form-row tight>
                <x-input name="styleguide_bare" placeholder="A bare input" />
                <x-input name="styleguide_invalid" invalid placeholder="Invalid" />
                <x-select name="styleguide_bare_select"><option>A bare select</option></x-select>
            </x-form-row>
            <x-input name="styleguide_full" full placeholder="A bare input, full width" />
            <x-textarea name="styleguide_bare_area">A bare textarea.</x-textarea>
            <x-fieldset legend="A fieldset (stacked, gap 2)">
                <x-checkbox name="styleguide_check">A checkbox</x-checkbox>
                <x-radio name="styleguide_radio" value="a">A radio button</x-radio>
                <x-radio name="styleguide_radio" value="b">Another radio button</x-radio>
            </x-fieldset>
            <x-fieldset legend="A fieldset (not stacked)" :stack="false">
                <x-checkbox name="styleguide_check_2" class="text-sm font-semibold">A checkbox with a bold label</x-checkbox>
            </x-fieldset>
            <x-fieldset legend="A fieldset (gap 1)" :gap="1">
                <x-checkbox name="styleguide_check_3">One</x-checkbox>
                <x-checkbox name="styleguide_check_4">Two</x-checkbox>
            </x-fieldset>
            <x-fieldset legend="A fieldset with no box" :box="false" :gap="1" legend-class="font-semibold text-heading">
                <x-checkbox name="styleguide_check_5">One</x-checkbox>
            </x-fieldset>
            <x-form-row as="form" tight action="#">
                <x-input name="styleguide_row_form" placeholder="A form that is its own row" />
                <x-button type="button" size="sm">Go</x-button>
            </x-form-row>
            <x-form-actions>
                <x-button type="button">Save</x-button>
                <x-button type="button" variant="secondary">Cancel</x-button>
            </x-form-actions>
        </div>
    </section>

    <section id="component-collapsible-section">
        <x-section-heading>collapsible-section, fold-card, dialog</x-section-heading>
        <x-collapsible-section summary="A short line beside the heading">
            <x-slot:heading>A collapsible section (closed)</x-slot:heading>
            <x-help>What it holds.</x-help>
        </x-collapsible-section>
        <x-collapsible-section tone="teal" open :level="3">
            <x-slot:heading>A collapsible section, tone teal, open, h3</x-slot:heading>
            <x-help>What it holds.</x-help>
        </x-collapsible-section>
        <div class="mb-4 flex flex-col gap-2">
            <x-fold-card>
                <x-slot:summary><span class="font-semibold">A fold card</span> <x-badge>badge</x-badge></x-slot:summary>
                <x-help>The rest of the card.</x-help>
            </x-fold-card>
            <x-fold-card muted>
                <x-slot:summary><span class="font-semibold">A muted fold card, for something past</span></x-slot:summary>
                <x-help>The rest of the card.</x-help>
            </x-fold-card>
        </div>
        <div class="flex flex-wrap items-center gap-4">
            <x-dialog id="styleguide-dialog" title="A pop-up opened by a link">
                <x-help class="mb-3">The form in a pop-up sends a hidden "dialog" field, so a refused save opens it again.</x-help>
                <form method="dialog"><x-button>Close</x-button></form>
            </x-dialog>
            <x-dialog id="styleguide-dialog-button" title="A pop-up opened by a button" button>
                <form method="dialog"><x-button>Close</x-button></form>
            </x-dialog>
            <x-photo id="styleguide-photo" alt="A made-up photo" src="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' width='600' height='400'%3E%3Crect width='600' height='400' fill='%23cfe8e6'/%3E%3Ccircle cx='300' cy='200' r='90' fill='%23e8833a'/%3E%3C/svg%3E" />
            <x-photo id="styleguide-photo-file" alt="A photo no browser can draw" src="#component-dialog" :viewable="false" />
        </div>
    </section>

    <section id="component-icon">
        <x-section-heading>icon, two-step-lock</x-section-heading>
        <div class="flex items-center gap-4">
            <x-icon name="chevron-down" class="size-5" />
            <x-icon name="menu" class="size-5" />
            <x-icon name="star" class="size-5" />
            <x-two-step-lock />
        </div>
    </section>

    <section id="component-nav-menu">
        <x-section-heading>nav-link, nav-menu</x-section-heading>
        <nav aria-label="Menu examples" class="flex flex-wrap items-center gap-1 rounded-lg bg-header bg-header-fill p-2">
            <x-nav-link href="#">A menu link</x-nav-link>
            <x-nav-link href="#" current>The current page</x-nav-link>
            <x-nav-menu label="A fold-out" :items="[['label' => 'First', 'href' => '#'], ['label' => 'Second', 'href' => '#', 'current' => true]]" current :badge="2" badge-label="2 things to check" />
        </nav>
    </section>

    <section id="component-print-header">
        <x-section-heading>print-header</x-section-heading>
        <x-help>Shown on paper only: print this page to see it.</x-help>
        <x-print-header title="Style guide" />
    </section>

    <section id="component-bend-mail">
        <x-section-heading>bend-mail</x-section-heading>
        <x-help>The frame of every mail BMS sends (greeting, body, why the person gets it, sign-off). It renders only inside a mail, so it is not drawn here.</x-help>
    </section>
@endsection
