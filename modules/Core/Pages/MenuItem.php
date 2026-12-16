<?php

namespace Modules\Core\Pages;

use Closure;
use Modules\Core\Models\Contact;

/**
 * One entry in the site menu, added by the module that owns its page (see Menu). It shows only while its
 * module is switched on and, if it names an ability, to whoever has it.
 */
final class MenuItem
{
    /**
     * @param  string|Closure(Contact): ?string  $href  the page; a closure works it out for the person, null hides the item
     * @param  string|list<string>|null  $pattern  the paths it lights up on; without one, its own page and the pages under it
     * @param  ?Closure(Contact): int  $count  a number shown after the label and, summed, as a badge on its fold-out
     * @param  ?Closure(int): string  $countLabel  the count in words, for the badge's label
     */
    public function __construct(
        public readonly string $module,
        public readonly string $label,
        public readonly string|Closure $href,
        public readonly ?string $ability = null,
        public readonly string|array|null $pattern = null,
        public readonly int $order = 0,
        public readonly ?Closure $count = null,
        public readonly ?Closure $countLabel = null,
    ) {}

    /** @return list<string> the paths this item lights up on, as request()->is() takes them; none for an item whose page depends on the person */
    public function patterns(): array
    {
        if ($this->pattern !== null) {
            return (array) $this->pattern;
        }
        if (! is_string($this->href)) {
            return [];
        }
        $href = ltrim($this->href, '/');

        return [$href, $href.'/*'];
    }
}
