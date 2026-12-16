<?php

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;

// One print header and one print button for every printable page (#230).

it('prints one header: the site, the moment printed, an optional title and the detail in the slot', function () {
    $this->travelTo(CarbonImmutable::parse('2027-01-20 14:05', 'Australia/Sydney'));

    $html = Blade::render('<x-print-header title="NA Roll">Recorded from <b>then</b>.</x-print-header>');

    expect($html)->toContain('hidden')->toContain('print:block')
        ->toContain('Bend Management System, printed 20 Jan 2027, 2:05 pm')
        ->toContain('NA Roll')->toContain('Recorded from <b>then</b>.');
    expect(Blade::render('<x-print-header />'))->not->toContain('text-xl');
});

it('escapes the title', function () {
    expect(Blade::render('<x-print-header :title="$t" />', ['t' => '<i>x</i>']))->toContain('&lt;i&gt;x&lt;/i&gt;');
});

it('draws a print button that is never printed itself', function () {
    expect(Blade::render('<x-print-button />'))->toContain('data-print')->toContain('print:hidden')->toContain('>Print</button>');
    expect(Blade::render('<x-print-button>Print these codes</x-print-button>'))->toContain('>Print these codes</button>');
});

it('leaves no hand-made print button or print header in a view', function () {
    $views = collect(glob(base_path('modules/*/resources/views')) ?: [])
        ->flatMap(fn (string $dir) => File::allFiles($dir))
        ->map(fn (SplFileInfo $file) => $file->getPathname());
    $offenders = $views
        ->filter(fn (string $path) => preg_match('/<(button|x-button)[^>]*\bdata-print\b|class="[^"]*\bhidden print:block/', (string) file_get_contents($path)) === 1)
        ->values()->all();

    expect($views->count())->toBeGreaterThan(50)->and($offenders)->toBe([]);
});
