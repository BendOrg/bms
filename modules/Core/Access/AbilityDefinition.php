<?php

namespace Modules\Core\Access;

/**
 * One thing a person may be allowed to do. A module declares its abilities; an access group ticks them.
 * An object rule is checked on a record for everyone and is never ticked.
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
    ) {}
}
