<?php

namespace Modules\Core\TwoStep;

use Illuminate\Contracts\Foundation\Application;
use Modules\Core\Access\AbilityDefinition;
use Modules\Core\Access\AbilityRegistry;
use Modules\Core\Access\Access;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;
use Modules\Core\Models\TwoStepLogin;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Who must use two-step log-in: a system admin, and anyone holding an ability that is not self-service.
 * A leaving user's abilities never count.
 */
class TwoStepRule
{
    public function __construct(
        private readonly Access $access,
        private readonly AbilityRegistry $abilities,
        private readonly ModuleRegistry $modules,
        private readonly Application $app,
    ) {}

    public function needs(Contact $contact): bool
    {
        return $contact->isSystemAdmin() || $this->reasons($contact) !== [];
    }

    public function mustSetUp(Contact $contact): bool
    {
        if ($this->offLocally()) {
            return false;
        }

        return TwoStepLogin::currentFor($contact) === null && ($this->needs($contact) || TwoStepLogin::everHad($contact));
    }

    /**
     * A local copy may stop sending anyone to set-up (BMS_TWO_STEP_OFF), so the made-up officers can be clicked
     * through. Any other environment ignores it. A log-in that already set up two-step log-in still gives its code.
     */
    public function offLocally(): bool
    {
        return $this->app->environment('local') && config('bms.two_step_off') === true;
    }

    /** @return list<AbilityDefinition> */
    public function reasons(Contact $contact): array
    {
        if ($contact->isLeavingUser()) {
            return [];
        }

        return $this->locked($this->access->abilitiesOf($contact));
    }

    /** @return list<AbilityDefinition> */
    public function forGroup(AccessGroup $group): array
    {
        return $this->locked($group->abilities()->orderBy('ability')->pluck('ability')->all());
    }

    /**
     * @param  list<string>  $keys
     * @return list<AbilityDefinition>
     */
    private function locked(array $keys): array
    {
        $found = [];
        foreach ($keys as $key) {
            $definition = $this->abilities->get($key);
            if ($definition !== null && ! $definition->selfService && ! $definition->objectRule && $this->modules->isOn($definition->module)) {
                $found[] = $definition;
            }
        }

        return $found;
    }
}
