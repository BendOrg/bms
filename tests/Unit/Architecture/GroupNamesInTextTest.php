<?php

/*
 * Access groups are data: officers rename them and move ticks between them, so text that people read
 * names who does a job by its function ("whoever keeps the register"), never a group (#152, rule 8).
 * This looks for the starter groups' distinctive names in the strings of the application's PHP and in
 * its views. Comments, tests and the seeders that make the starter groups may name them.
 */

const GROUP_NAMES_IN_TEXT = ['finance team', 'admin team', 'bookkeepers'];

/** @return list<string> the paths, from the project root, of the PHP and Blade files people's text lives in */
function textFiles(): array
{
    $root = dirname(__DIR__, 3);
    $files = [];
    foreach (['app', 'modules', 'resources/views'] as $dir) {
        $walk = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root.'/'.$dir, FilesystemIterator::SKIP_DOTS));
        foreach ($walk as $file) {
            $path = substr($file->getPathname(), strlen($root) + 1);
            if (! str_ends_with($path, '.php') || preg_match('#/(tests|Seeders|database)/#', $path) === 1 || str_ends_with($path, '/StarterGroups.php')) {
                continue;
            }
            $files[] = $path;
        }
    }

    return $files;
}

it('names no access group in text that people read', function () {
    $root = dirname(__DIR__, 3);
    $found = [];
    foreach (textFiles() as $path) {
        $source = (string) file_get_contents($root.'/'.$path);
        if (str_ends_with($path, '.blade.php')) {
            $texts = [(string) preg_replace('/\{\{--.*?--\}\}/s', '', $source)];
        } else {
            $texts = [];
            foreach (token_get_all($source) as $token) {
                if (is_array($token) && in_array($token[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE, T_INLINE_HTML], true)) {
                    $texts[] = $token[1];
                }
            }
        }
        foreach ($texts as $text) {
            foreach (GROUP_NAMES_IN_TEXT as $name) {
                if (str_contains(strtolower($text), $name)) {
                    $found[] = "{$path}: {$name}";
                }
            }
        }
    }

    expect(array_values(array_unique($found)))->toBe([], 'Name the job ("whoever keeps the register"), not the access group that holds it today.');
});
