<?php

namespace Modules\Core\Logins;

use DomainException;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Models\Contact;

/**
 * BMS keeps at least one current, switched-on system admin, so nobody locks everyone out. Thrown when a
 * change would take the last one away: a new kind of log-in, an ended log-in, a switch-off or a withdrawal.
 */
class LastSystemAdmin extends DomainException
{
    public const MESSAGE = 'BMS needs at least one system admin.';

    public function __construct()
    {
        parent::__construct(self::MESSAGE);
    }

    /**
     * Refuses when no current, switched-on system admin but this contact would remain. Call it inside the
     * transaction that makes the change: it locks every system admin's row first, so two system admins
     * removing each other at the same moment cannot both pass. The second waits for the first, then counts
     * again and finds itself the last.
     */
    public static function guard(Contact $leaving): void
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('LastSystemAdmin::guard() runs inside the transaction that removes the system admin.');
        }

        $others = Contact::current()
            ->where('login', LoginKind::SystemAdmin->value)
            ->where('active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id')
            ->reject(fn (int $id) => $id === $leaving->id);

        if ($others->isEmpty()) {
            throw new self;
        }
    }

    /** How many current, switched-on system admins there are. */
    public static function count(): int
    {
        return Contact::current()->where('login', LoginKind::SystemAdmin->value)->where('active', true)->count();
    }
}
