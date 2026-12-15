<?php

namespace Modules\Core\Privacy;

use Carbon\CarbonImmutable;
use Modules\Core\Logins\LastSystemAdmin;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;

class CorePersonalData implements PersonalData
{
    public function module(): string
    {
        return 'core';
    }

    public function references(): array
    {
        $kept = [['access_group_members', 'contact_id'], ['removal_requests', 'contact_id'], ['two_step_logins', 'contact_id']];
        $actor = [
            ['access_group_abilities', 'granted_by'], ['access_group_members', 'added_by'], ['module_switches', 'created_by'],
            ['policies', 'signed_by'], ['policy_settings', 'created_by'], ['policy_versions', 'adopted_by'],
            ['policy_versions', 'created_by'], ['policy_versions', 'reviewed_by'],
            ['removal_requests', 'asked_by'], ['removal_requests', 'prepared_by'], ['removal_requests', 'confirmed_by'],
            ['removal_requests', 'bills_settled_by'],
        ];
        foreach (['access_group_abilities', 'access_group_members', 'access_groups', 'ip_blocks', 'policy_settings', 'removal_requests', 'two_step_logins', 'two_step_recovery_codes'] as $table) {
            $actor[] = [$table, 'withdrawn_by'];
        }

        return [
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::KEPT), $kept),
            ...array_map(fn (array $c) => new ContactReference($c[0], $c[1], ContactReference::ACTOR), $actor),
        ];
    }

    public function blockers(Contact $c): array
    {
        if ($c->withdrawn_at === null && $c->active && $c->isSystemAdmin() && LastSystemAdmin::count() === 1) {
            return [new Blocker('only-system-admin', 'The only system admin', 'Make someone else a system admin')];
        }

        return [];
    }

    public function endOnRemoval(Contact $c, string $reason): void
    {
        TwoStepLogin::currentFor($c)?->withdrawWithCodes($reason);
    }

    public function wipeFiles(Contact $c): int
    {
        return 0;
    }

    public function isOnRoll(Contact $c): bool
    {
        return false;
    }

    public function leftRollOn(Contact $c): ?CarbonImmutable
    {
        return null;
    }

    public function hadBills(Contact $c): bool
    {
        return false;
    }

    public function billsStillOpen(Contact $c): bool
    {
        return false;
    }

    public function billsClosedAt(Contact $c): ?CarbonImmutable
    {
        return null;
    }
}
