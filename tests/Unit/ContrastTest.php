<?php

// The colour pairs the app combines reach their WCAG 2.1 contrast target (#221):
// 4.5:1 for text, 3:1 for icons and field borders. The colours are read from app.css.

function contrastBendColours(): array
{
    $css = file_get_contents(__DIR__.'/../../resources/css/app.css');
    preg_match_all('/--color-bend-([a-z-]+):\s*#([0-9A-Fa-f]{6});/', $css, $m, PREG_SET_ORDER);

    $colours = ['white' => 'FFFFFF'];
    foreach ($m as [, $name, $hex]) {
        $colours[$name] = $hex;
    }

    return $colours;
}

function contrastRelativeLuminance(string $hex): float
{
    $channel = function (int $value): float {
        $c = $value / 255;

        return $c <= 0.03928 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    };
    [$r, $g, $b] = array_map('hexdec', str_split($hex, 2));

    return 0.2126 * $channel($r) + 0.7152 * $channel($g) + 0.0722 * $channel($b);
}

function contrastRatio(string $a, string $b): float
{
    [$light, $dark] = [max(contrastRelativeLuminance($a), contrastRelativeLuminance($b)), min(contrastRelativeLuminance($a), contrastRelativeLuminance($b))];

    return ($light + 0.05) / ($dark + 0.05);
}

it('reaches the contrast target for every pair the app uses', function (string $fg, string $bg, float $target) {
    $colours = contrastBendColours();

    expect($colours)->toHaveKeys([$fg, $bg]);
    expect(contrastRatio($colours[$fg], $colours[$bg]))->toBeGreaterThanOrEqual($target);
})->with([
    // A blend is checked at both of its ends (#438).
    'ink on the header and primary button, orange end' => ['ink', 'orange-bright', 4.5],
    'ink on the header and primary button, amber end' => ['ink', 'amber', 4.5],
    'ink on the amber action tile, butter end' => ['ink', 'butter', 4.5],
    'teal-dark on the secondary button, aqua end' => ['teal-dark', 'aqua', 4.5],
    'teal-dark on the secondary button, ice end' => ['teal-dark', 'ice', 4.5],
    'leaf-dark on the leaf action tile, butter end' => ['leaf-dark', 'butter', 4.5],
    'leaf-dark on the leaf action tile, aqua end' => ['leaf-dark', 'aqua', 4.5],
    'white icon on the orange badge' => ['white', 'orange', 3.0],
    'white icon on the amber badge' => ['white', 'amber-ink', 3.0],
    'white on teal (footer, current page of a list)' => ['white', 'teal', 4.5],
    'butter on teal (footer notice)' => ['butter', 'teal', 4.5],
    'teal-dark on teal-light (signed badge, info box)' => ['teal-dark', 'teal-light', 4.5],
    'amber-ink on butter (warn badge)' => ['amber-ink', 'butter', 4.5],
    'soft on line (muted badge and fold card)' => ['soft', 'line', 4.5],
    'teal link on line (muted fold card)' => ['teal', 'line', 4.5],
    'soft on butter (warn tile)' => ['soft', 'butter', 4.5],
    'soft on zebra rows' => ['soft', 'zebra', 4.5],
    'orange-dark on orange-light (pill)' => ['orange-dark', 'orange-light', 4.5],
    'amber-ink on amber-light (pill)' => ['amber-ink', 'amber-light', 4.5],
    'leaf-dark on leaf-light (pill)' => ['leaf-dark', 'leaf-light', 4.5],
    'ink on ground' => ['ink', 'ground', 4.5],
    'soft on ground' => ['soft', 'ground', 4.5],
    'soft on white' => ['soft', 'white', 4.5],
    'teal link on white' => ['teal', 'white', 4.5],
    'teal link on ground' => ['teal', 'ground', 4.5],
    'teal link on zebra rows' => ['teal', 'zebra', 4.5],
    'teal link on the warn flash' => ['teal', 'peach', 4.5],
    'teal link on the status flash' => ['teal', 'butter', 4.5],
    'ink on the warn flash' => ['ink', 'peach', 4.5],
    'orange heading on ground' => ['orange', 'ground', 4.5],
    'orange heading on orange-light' => ['orange', 'orange-light', 4.5],
    'placeholder on white' => ['placeholder', 'white', 4.5],
    'two-step lock on white' => ['amber-ink', 'white', 3.0],
    'field border on white' => ['field', 'white', 3.0],
    'teal progress bar on its track' => ['teal', 'line', 3.0],
]);

it('keeps the combinations that failed out of the views', function () {
    $root = realpath(__DIR__.'/../..');
    $files = array_merge(
        glob($root.'/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
        glob($root.'/modules/*/resources/views/{,*/,*/*/}*.blade.php', GLOB_BRACE),
    );

    $offending = [];
    foreach ($files as $file) {
        $text = file_get_contents($file);
        // White text on the orange blend is below 4.5:1 (#438), and so is faded white; the amber lock is below 3:1 on white.
        if (preg_match('/text-amber-500|text-white[^"]*opacity-80|(?:bg-header|bg-primary|bg-tone)\b[^"\']*text-white|text-white[^"\']*(?:bg-header|bg-primary|bg-tone)\b/', $text)) {
            $offending[] = str_replace($root.'/', '', $file);
        }
    }

    expect($offending)->toBe([]);
});

// Mail and the browser's theme colour cannot read the theme, so they repeat its values (#231, #438).
it('uses only palette colours in the mail theme and the theme colour', function () {
    $root = __DIR__.'/../../resources/views/';
    preg_match_all('/#[0-9a-f]{6}\b/i', file_get_contents($root.'vendor/mail/html/themes/default.css').file_get_contents($root.'partials/head.blade.php'), $m);
    $error = 'DC2626'; // the error button's red, which the boards do not have

    expect(array_values(array_diff(array_unique(array_map(fn (string $hex): string => strtoupper(ltrim($hex, '#')), $m[0])), array_map('strtoupper', contrastBendColours()), [$error])))->toBe([]);
});
