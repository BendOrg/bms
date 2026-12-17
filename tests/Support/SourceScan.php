<?php

namespace Tests\Support;

/**
 * Reads the project's own source for the architecture tests (#133): which files there are, which
 * classes a file names, and its code with comments and strings taken out. Paths are relative to the
 * project root, with forward slashes, so a failure names the file as `git` does.
 */
final class SourceScan
{
    public static function root(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Every .php file (Blade views included) under the given folders, relative to the root and sorted.
     *
     * @param  list<string>  $dirs  folders relative to the root, globs allowed (modules/*)
     * @return list<string>
     */
    public static function files(array $dirs): array
    {
        $root = self::root();
        $out = [];
        foreach ($dirs as $pattern) {
            foreach (glob($root.'/'.$pattern, GLOB_ONLYDIR) ?: [] as $dir) {
                $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
                foreach ($it as $file) {
                    if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                        $out[] = substr(str_replace('\\', '/', $file->getPathname()), strlen($root) + 1);
                    }
                }
            }
        }
        $out = array_values(array_unique($out));
        sort($out);

        return $out;
    }

    /**
     * The production code of the modules: everything under modules/ but their tests.
     *
     * @return list<string>
     */
    public static function moduleCode(): array
    {
        return array_values(array_filter(self::files(['modules']), fn (string $f) => ! self::isTest($f)));
    }

    /** @return list<string> */
    public static function testCode(): array
    {
        return array_values(array_filter(self::files(['modules', 'tests']), fn (string $f) => self::isTest($f) && ! str_starts_with($f, 'tests/Unit/Architecture/')));
    }

    public static function isTest(string $file): bool
    {
        return str_starts_with($file, 'tests/') || preg_match('#^modules/[^/]+/tests/#', $file) === 1;
    }

    public static function isMigration(string $file): bool
    {
        return str_contains($file, '/migrations/');
    }

    public static function isBlade(string $file): bool
    {
        return str_ends_with($file, '.blade.php');
    }

    /** The module a file under modules/ belongs to, null for any other file. */
    public static function module(string $file): ?string
    {
        return preg_match('#^modules/([^/]+)/#', $file, $m) === 1 ? $m[1] : null;
    }

    public static function read(string $file): string
    {
        return (string) file_get_contents(self::root().'/'.$file);
    }

    /**
     * The classes a file names under Modules\, with the line: imports (grouped ones too, `use Modules\{A\B, C\D}`),
     * fully qualified names, class names written in strings (`app('Modules\WorkHours\X')`) and (in Blade views,
     * which are not tokenised) any Modules\... text. Comments do not count.
     *
     * @return list<array{line: int, name: string}>
     */
    public static function moduleNames(string $file): array
    {
        return self::qualifiedNames($file, 'Modules');
    }

    /**
     * The classes a file names under the given root namespace (Modules, Tests), as moduleNames() does.
     *
     * @return list<array{line: int, name: string}>
     */
    public static function qualifiedNames(string $file, string $root): array
    {
        $source = self::read($file);
        $prefix = $root.'\\';
        $out = [];
        if (self::isBlade($file)) {
            foreach (explode("\n", $source) as $i => $line) {
                if (preg_match_all('/\\\\?'.preg_quote($root, '/').'\\\\+[A-Za-z0-9_\\\\]+/', $line, $m) > 0) {
                    foreach ($m[0] as $name) {
                        $out[] = ['line' => $i + 1, 'name' => self::className($name)];
                    }
                }
            }

            return $out;
        }
        $tokens = array_values(array_filter(token_get_all($source), fn ($t) => ! is_array($t) || ! in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $group = null;   // inside the braces of a grouped import: the part before them
        foreach ($tokens as $i => $token) {
            if ($token === '}') {
                $group = null;
            }
            if (! is_array($token)) {
                continue;
            }
            [$id, $text, $line] = $token;
            // use Modules\{...} or use Modules\WorkHours\{...}: the name before "\{" starts every name inside.
            if (in_array($id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true) && $group === null
                && ($tokens[$i + 1] ?? null) !== null && is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_NS_SEPARATOR && ($tokens[$i + 2] ?? null) === '{') {
                $group = ltrim($text, '\\').'\\';

                continue;
            }
            if ($group !== null && in_array($id, [T_STRING, T_NAME_QUALIFIED], true) && ! (is_array($tokens[$i - 1]) && $tokens[$i - 1][0] === T_AS)) {
                $text = $group.$text;
            } elseif (in_array($id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) {
                if (preg_match_all('/\\\\?'.preg_quote($root, '/').'\\\\+[A-Za-z0-9_\\\\]+/', $text, $m) > 0) {
                    foreach ($m[0] as $name) {
                        $out[] = ['line' => $line, 'name' => self::className($name)];
                    }
                }

                continue;
            } elseif (! in_array($id, [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $name = ltrim($text, '\\');
            if (str_starts_with($name, $prefix)) {
                $out[] = ['line' => $line, 'name' => $name];
            }
        }

        return $out;
    }

    /** A class name as written in code or in a string (doubled backslashes, a leading one), made plain. */
    private static function className(string $written): string
    {
        return rtrim(ltrim((string) preg_replace('/\\\\+/', '\\', $written), '\\'), '\\');
    }

    /**
     * The string literals of a file, with the line each starts on: in PHP every quoted string and each text
     * piece of an interpolated one; in a Blade view every quoted text on one line, and each component tag
     * `<x-key::name` as the text `key::name`. Comments do not count. The architecture tests read route names,
     * view names, setting keys and table names from them (#339).
     *
     * @return list<array{line: int, text: string}>
     */
    public static function strings(string $file): array
    {
        $source = self::read($file);
        $out = [];
        if (self::isBlade($file)) {
            $source = (string) preg_replace_callback('/\{\{--.*?--\}\}/s', fn (array $m) => str_repeat("\n", substr_count($m[0], "\n")), $source);
            // Single and double quotes are read apart, as PHP inside an attribute ("{{ route('x') }}") nests them.
            foreach (explode("\n", $source) as $i => $line) {
                foreach (['/\'([^\'\\\\\n]*)\'/', '/"([^"\\\\\n]*)"/', '/<x-([a-z0-9-]+::[a-z0-9.-]+)/'] as $pattern) {
                    preg_match_all($pattern, $line, $m);
                    foreach ($m[1] as $text) {
                        $out[] = ['line' => $i + 1, 'text' => $text];
                    }
                }
            }

            return $out;
        }
        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                continue;
            }
            if ($token[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out[] = ['line' => $token[2], 'text' => stripcslashes(substr($token[1], 1, -1))];
            } elseif ($token[0] === T_ENCAPSED_AND_WHITESPACE) {
                $out[] = ['line' => $token[2], 'text' => $token[1]];
            }
        }

        return $out;
    }

    /**
     * The functions and constants a file declares at file level, outside any class or closure: in a test
     * file these are global, so two files that declare the same name cannot be loaded together (#247).
     *
     * @return list<array{kind: 'function'|'const', name: string, line: int}>
     */
    public static function globals(string $file): array
    {
        $tokens = token_get_all(self::read($file));
        $out = [];
        $depth = 0;
        $count = count($tokens);
        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            if ($token === '{' || (is_array($token) && in_array($token[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
            } elseif ($token === '}') {
                $depth--;
            } elseif ($depth === 0 && is_array($token) && in_array($token[0], [T_FUNCTION, T_CONST], true)) {
                $next = self::nextToken($tokens, $i);
                if ($next !== null && $tokens[$next] === '&') {
                    $next = self::nextToken($tokens, $next);
                }
                if ($next !== null && is_array($tokens[$next]) && $tokens[$next][0] === T_STRING) {
                    $out[] = ['kind' => $token[0] === T_FUNCTION ? 'function' : 'const', 'name' => $tokens[$next][1], 'line' => $tokens[$next][2]];
                }
            }
        }

        return $out;
    }

    /**
     * The plain function calls in a file (name followed by "("), not methods, static calls, `new` or
     * declarations.
     *
     * @return list<array{name: string, line: int}>
     */
    public static function functionCalls(string $file): array
    {
        $tokens = token_get_all(self::read($file));
        $out = [];
        foreach ($tokens as $i => $token) {
            if (! is_array($token) || ! in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)) {
                continue;
            }
            $next = self::nextToken($tokens, $i);
            $prev = self::previousToken($tokens, $i);
            $before = $prev === null ? null : (is_array($tokens[$prev]) ? $tokens[$prev][0] : $tokens[$prev]);
            if ($next !== null && $tokens[$next] === '(' && ! in_array($before, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW, T_FUNCTION, T_CONST], true)) {
                $out[] = ['name' => ltrim($token[1], '\\'), 'line' => $token[2]];
            }
        }

        return $out;
    }

    /** @param  array<int, mixed>  $tokens */
    private static function nextToken(array $tokens, int $i): ?int
    {
        for ($j = $i + 1; $j < count($tokens); $j++) {
            if (! is_array($tokens[$j]) || ! in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $j;
            }
        }

        return null;
    }

    /** @param  array<int, mixed>  $tokens */
    private static function previousToken(array $tokens, int $i): ?int
    {
        for ($j = $i - 1; $j >= 0; $j--) {
            if (! is_array($tokens[$j]) || ! in_array($tokens[$j][0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                return $j;
            }
        }

        return null;
    }

    /**
     * The file's code with comments taken out and every string literal replaced by '' (so a word in a
     * message does not count as code). Line breaks stay where they were, so line numbers still hold.
     * Blade views are returned as they are.
     */
    public static function code(string $file, bool $keepStrings = false): string
    {
        $source = self::read($file);
        if (self::isBlade($file)) {
            return $source;
        }
        $out = '';
        foreach (token_get_all($source) as $token) {
            if (! is_array($token)) {
                $out .= $token;

                continue;
            }
            [$id, $text] = $token;
            $out .= match (true) {
                in_array($id, [T_COMMENT, T_DOC_COMMENT], true) => str_repeat("\n", substr_count($text, "\n")),
                ! $keepStrings && in_array($id, [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true) => "''".str_repeat("\n", substr_count($text, "\n")),
                default => $text,
            };
        }

        return $out;
    }

    /**
     * The places in a file's code (comments and strings taken out) that match $pattern.
     *
     * @return list<string> "path:line: matched text"
     */
    public static function grep(string $file, string $pattern, bool $keepStrings = false): array
    {
        $out = [];
        foreach (explode("\n", self::code($file, $keepStrings)) as $i => $line) {
            if (preg_match($pattern, $line, $m) === 1) {
                $out[] = $file.':'.($i + 1).': '.trim($m[0]);
            }
        }

        return $out;
    }

    /**
     * Every match of $pattern in a file's code (comments and strings taken out), several on a line too.
     *
     * @return list<string> "path:line: matched text"
     */
    public static function grepAll(string $file, string $pattern): array
    {
        $out = [];
        foreach (explode("\n", self::code($file)) as $i => $line) {
            foreach (preg_match_all($pattern, $line, $m) > 0 ? $m[0] : [] as $match) {
                $out[] = $file.':'.($i + 1).': '.trim($match);
            }
        }

        return $out;
    }

    /**
     * The file's code cut into statements at each ";", each with the line it starts on. Rough, but
     * enough to see a chained call (Model::query()->where(...)->update(...)) as one piece.
     *
     * @return list<array{line: int, text: string}>
     */
    public static function statements(string $file): array
    {
        $code = self::code($file);
        $out = [];
        $line = 1;
        foreach (explode(';', $code) as $piece) {
            $lead = strlen($piece) - strlen(ltrim($piece));
            $out[] = ['line' => $line + substr_count(substr($piece, 0, $lead), "\n"), 'text' => preg_replace('/\s+/', ' ', trim($piece)) ?? ''];
            $line += substr_count($piece, "\n");
        }

        return $out;
    }

    /**
     * Compares what the code does with a list of known exceptions: new breaks and stale entries both
     * fail, so the list only shrinks.
     *
     * @param  list<string>  $found
     * @param  list<string>  $allowed
     */
    public static function expectOnlyKnown(array $found, array $allowed, string $rule): void
    {
        $found = array_values(array_unique($found));
        $new = array_values(array_diff($found, $allowed));
        $stale = array_values(array_diff($allowed, $found));

        expect($new)->toBe([], "{$rule}. New breaks (fix them; do not add them to the list without an issue):\n".implode("\n", $new))
            ->and($stale)->toBe([], "These listed exceptions are gone: take them off the list.\n".implode("\n", $stale));
    }
}
