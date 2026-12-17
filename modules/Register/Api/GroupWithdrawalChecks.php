<?php

namespace Modules\Register\Api;

use Closure;
use Modules\Register\Models\Group;

/**
 * What other modules hang off a community group, so it is not withdrawn under them (#326). A module adds
 * its check from its service provider (Work hours: its open projects); a check returns why the group cannot
 * be withdrawn, or null. Every check is asked, whether its module is switched on or not: switching a module
 * off leaves its records in place. The register asks under the group's lock, in the order the checks were
 * added, and stops at the first reason.
 */
class GroupWithdrawalChecks
{
    /** @var list<Closure(Group): ?string> */
    private array $checks = [];

    /** @param  Closure(Group): ?string  $check */
    public function add(Closure $check): void
    {
        $this->checks[] = $check;
    }

    /** The first reason the group cannot be withdrawn, or null. */
    public function problemWith(Group $group): ?string
    {
        foreach ($this->checks as $check) {
            if (($problem = $check($group)) !== null) {
                return $problem;
            }
        }

        return null;
    }
}
