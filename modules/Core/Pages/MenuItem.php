<?php

namespace Modules\Core\Pages;

use Closure;
use Illuminate\Support\Str;
use Modules\Core\Models\Contact;

/**
 * One entry in the site menu, added by the module that owns its page (see Menu). It shows only while its
 * module is switched on and, if it names an ability, to whoever has it.
 */
final class MenuItem
{
    /**
     * @param  string|Closure(Contact): ?string  $route  the page's route name; a closure works out the address for the person, null hides the item
     * @param  string|list<string>|null  $pattern  the route names it lights up on, as routeIs() takes them (`wh.periods.*`); without one, its own route
     * @param  ?Closure(Contact): int  $count  a number shown after the label and, summed, as a badge on its fold-out
     * @param  ?Closure(int): string  $countLabel  the count in words, for the badge's label
     */
    public function __construct(
        public readonly string $module,
        public readonly string $label,
        public readonly string|Closure $route,
        public readonly ?string $ability = null,
        public readonly string|array|null $pattern = null,
        public readonly int $order = 0,
        public readonly ?Closure $count = null,
        public readonly ?Closure $countLabel = null,
    ) {}

    /** @return list<string> the route names this item lights up on, as routeIs() takes them; none for an item whose page depends on the person and that names no pattern */
    public function patterns(): array
    {
        if ($this->pattern !== null) {
            return (array) $this->pattern;
        }

        return is_string($this->route) ? [$this->route] : [];
    }

    /** Whether the item lights up on the page of this route name. */
    public function matches(?string $routeName): bool
    {
        return $routeName !== null && Str::is($this->patterns(), $routeName);
    }

    /**
     * How closely the item fits the page of this route name, for choosing the one item to light up: null when it
     * does not match, its own route name named in full beats any pattern, and a longer pattern (`wh.periods.*`)
     * beats a shorter one (`wh.*`).
     */
    public function closeness(?string $routeName): ?int
    {
        if (! $this->matches($routeName)) {
            return null;
        }
        $best = 0;
        foreach ($this->patterns() as $pattern) {
            if ($pattern === $routeName) {
                return PHP_INT_MAX;
            }
            if (Str::is($pattern, (string) $routeName)) {
                $best = max($best, strlen(rtrim($pattern, '*')));
            }
        }

        return $best;
    }

    /** The item's address for the person, relative to the site; null hides the item. */
    public function href(Contact $user): ?string
    {
        return is_string($this->route) ? route($this->route, [], false) : ($this->route)($user);
    }
}
