<?php

namespace Modules\Core\Access;

/**
 * What kind of log-in a contact has. A user may do what their access groups allow; a system admin
 * passes every ability check (never an object rule, a person rule or a switched-off module); a leaving
 * user has left Bend and sees only their own pages until the log-in is switched off.
 */
enum LoginKind: string
{
    case None = 'none';
    case User = 'user';
    case SystemAdmin = 'system_admin';
    case LeavingUser = 'leaving_user';

    public function label(): string
    {
        return match ($this) {
            self::None => 'No log-in',
            self::User => 'User',
            self::SystemAdmin => 'System admin',
            self::LeavingUser => 'Leaving user',
        };
    }
}
