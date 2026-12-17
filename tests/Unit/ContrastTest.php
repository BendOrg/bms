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
    'white on orange (header, primary button)' => ['white', 'orange', 4.5],
    'white on orange-dark (button and menu hover)' => ['white', 'orange-dark', 4.5],
    'ink on ground' => ['ink', 'ground', 4.5],
    'soft on ground' => ['soft', 'ground', 4.5],
    'soft on white' => ['soft', 'white', 4.5],
    'teal link on white' => ['teal', 'white', 4.5],
    'teal link on ground' => ['teal', 'ground', 4.5],
    'teal link on the warn flash' => ['teal', 'peach', 4.5],
    'teal link on the status flash' => ['teal', 'butter', 4.5],
    'ink on the warn flash' => ['ink', 'peach', 4.5],
    'orange heading on ground' => ['orange', 'ground', 4.5],
    'orange heading on orange-light' => ['orange', 'orange-light', 4.5],
    'placeholder on white' => ['placeholder', 'white', 4.5],
    'two-step lock on white' => ['amber-ink', 'white', 3.0],
    'field border on white' => ['field', 'white', 3.0],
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
        // White text on these is below 4.5:1; the amber lock is below 3:1 on white.
        if (preg_match('/hover:bg-bend-orange-bright|hover:bg-white\/15|text-amber-500|text-white[^"]*opacity-80/', $text)) {
            $offending[] = str_replace($root.'/', '', $file);
        }
    }

    expect($offending)->toBe([]);
});
