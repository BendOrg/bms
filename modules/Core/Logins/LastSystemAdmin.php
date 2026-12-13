<?php

namespace Modules\Core\Logins;

use DomainException;
use Illuminate\Support\Collection;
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
     * transaction that makes the change: it locks every system admin's row first (lockAdmins()), so two
     * system admins removing each other at the same moment cannot both pass. The second waits for the first,
     * then counts again and finds itself the last.
     *
     * A caller that also locks the contact's own row calls lockAdmins() before that, and passes the ids
     * here, so every path takes its locks in the same order and two such changes never deadlock.
     *
     * @param  Collection<int, int>|null  $admins  the ids lockAdmins() returned in this transaction
     */
    public static function guard(Contact $leaving, ?Collection $admins = null): void
    {
        $admins ??= self::lockAdmins();

        if ($admins->reject(fn (int $id) => $id === $leaving->id)->isEmpty()) {
            throw new self;
        }
    }

    /**
     * Locks the rows of every current, switched-on system admin, in id order, and returns their ids. The
     * first lock any path that may remove a system admin takes.
     *
     * @return Collection<int, int>
     */
    public static function lockAdmins(): Collection
    {
        if (DB::transactionLevel() === 0) {
            throw new LogicException('LastSystemAdmin locks run inside the transaction that removes the system admin.');
        }

        return Contact::current()
            ->where('login', LoginKind::SystemAdmin->value)
            ->where('active', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }

    /** How many current, switched-on system admins there are. */
    public static function count(): int
    {
        return Contact::current()->where('login', LoginKind::SystemAdmin->value)->where('active', true)->count();
    }
}
