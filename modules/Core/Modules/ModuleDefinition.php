<?php

namespace Modules\Core\Modules;

/**
 * What a module declares about itself so it can be switched on and off (#75). Its abilities are
 * declared in the AbilityRegistry, which knows their module, so the central gate refuses them while it is off;
 * its menu items (Pages\Menu), page slots (Pages\PageSlots) and nightly jobs (Console\NightlyJobs) name it
 * too, and so go quiet with it. Its routes sit behind the `module:<key>` middleware.
 *
 * A module that stands on another switchable module requires it: it cannot be switched on while that one is
 * off, and that one cannot be switched off while it is on. Core, Groups and Register are defined too, with
 * `switchable: false`: they are always on and need no mention in `requires` (#137).
 *
 * Its code is the short prefix of the names it stores for good (#141): setting keys `<code>.`, tables
 * `<code>_`, commands `<code>:` and route names `<code>.`. Those names sit in production rows and the audit
 * trail, so a code never changes once released. Without one, the code is the key.
 */
final class ModuleDefinition
{
    /**
     * @param  list<string>  $owns  what the module owns, in words, for the Modules page
     * @param  list<string>  $requires  keys of the switchable modules it stands on
     * @param  string  $code  the short prefix of its persistent names (CLAUDE.md, "Persistent names")
     * @param  bool  $switchable  false for Core, Groups and Register, which are always on
     */
    public function __construct(
        public readonly string $key,
        public readonly string $name,
        public readonly string $description,
        public readonly array $owns,
        public readonly array $requires = [],
        public readonly string $code = '',
        public readonly bool $switchable = true,
    ) {}

    public function code(): string
    {
        return $this->code !== '' ? $this->code : $this->key;
    }
}
