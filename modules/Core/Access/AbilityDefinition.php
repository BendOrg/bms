<?php

namespace Modules\Core\Access;

/**
 * One thing a person may be allowed to do. A module declares its abilities; an access group ticks them.
 * An object rule is checked on a record for everyone and is never ticked.
 *
 * $requires names the abilities a group must already have before it may tick this one. Every ability that
 * changes something requires the view abilities of the pages it is used on (#190, #285); one with none is
 * listed in tests/Unit/Architecture/ChangeAbilityPrerequisitesTest.php. A group ticks them first, and cannot
 * untick one while this one is ticked.
 */
final class AbilityDefinition
{
    public function __construct(
        public readonly string $key,
        public readonly string $module,
        public readonly string $label,
        public readonly string $description,
        public readonly bool $changes,
        public readonly bool $objectRule = false,
        public readonly bool $selfService = false,
        /** @var list<string> */
        public readonly array $requires = [],
    ) {}
}
