<?php

namespace Modules\Core\Access;

use Illuminate\Support\Facades\Auth;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * A system admin viewing BMS as a member of one access group (#469). It only takes rights away: until they switch
 * back, the central Gate check gives them that group's ticks and nothing more, and actsAsSystemAdmin() says no.
 * The choice lives in the session; no log-in and no membership changes, and it never applies to anyone else.
 */
class ViewingAs
{
    private const string SESSION = 'core.viewing_as';

    public function __construct(private readonly Access $access) {}

    /** The group $user views BMS as, or null: not a system admin, not the one logged in here, not viewing, or the group is withdrawn. */
    public function group(Contact $user): ?AccessGroup
    {
        $chosen = $this->chosen();
        if ($chosen === null || ! $user->isSystemAdmin() || (int) Auth::id() !== $user->id) {
            return null;
        }

        return $this->access->currentGroup($chosen['id']);
    }

    public function start(AccessGroup $group): void
    {
        request()->session()->put(self::SESSION, ['id' => $group->id, 'name' => $group->name]);
    }

    public function stop(): void
    {
        if (request()->hasSession()) {
            request()->session()->forget(self::SESSION);
        }
    }

    /** The chosen group's name from the session alone, for the error page, which asks nothing of the database. */
    public function chosenName(): ?string
    {
        return $this->chosen()['name'] ?? null;
    }

    /** @return array{id: int, name: string}|null */
    private function chosen(): ?array
    {
        $chosen = request()->hasSession() ? request()->session()->get(self::SESSION) : null;

        return is_array($chosen) && is_int($chosen['id'] ?? null) && is_string($chosen['name'] ?? null) ? ['id' => $chosen['id'], 'name' => $chosen['name']] : null;
    }
}
