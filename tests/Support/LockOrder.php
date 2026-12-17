<?php

namespace Tests\Support;

use Closure;
use Illuminate\Support\Facades\DB;

/**
 * Shows that a parent row is locked before its children are checked and added (#193). "Check there is none,
 * then add one" holds only when the parent row is locked before the check: a lock on a set that may be empty
 * does not stop a second insert. Shared by the modules' lock tests (#142).
 */
final class LockOrder
{
    /**
     * Runs the request with the query log on and returns the SQL in order.
     *
     * @return list<string>
     */
    public static function queries(Closure $request): array
    {
        DB::flushQueryLog();
        DB::enableQueryLog();
        try {
            $request();
        } finally {
            DB::disableQueryLog();
        }

        return collect(DB::getQueryLog())->pluck('query')->values()->all();
    }

    /**
     * The parent's row is locked, and only then is the child table read and written.
     *
     * @param  list<string>  $sql
     */
    public static function lockedFirst(array $sql, string $parent, string $child): void
    {
        $find = function (callable $match) use ($sql): ?int {
            foreach ($sql as $i => $q) {
                if ($match($q)) {
                    return $i;
                }
            }

            return null;
        };
        $lock = $find(fn (string $q) => str_starts_with($q, 'select') && str_contains($q, "from `{$parent}`") && str_contains($q, 'for update'));
        $insert = $find(fn (string $q) => str_starts_with($q, "insert into `{$child}`"));

        expect($lock)->not->toBeNull("no lock on {$parent}")->and($insert)->not->toBeNull("no insert into {$child}");
        $checks = array_keys(array_filter($sql, fn (string $q, int $i) => $i > $lock && $i < $insert && str_starts_with($q, 'select') && str_contains($q, "from `{$child}`"), ARRAY_FILTER_USE_BOTH));
        expect($lock)->toBeLessThan($insert)
            ->and($checks)->not->toBe([], "{$child} is not checked between the lock on {$parent} and the insert");
    }
}
