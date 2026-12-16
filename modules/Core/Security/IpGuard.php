<?php

namespace Modules\Core\Security;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\Core\Models\IpBlock;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * Counts failed log-ins per address across all accounts, and blocks an address that fails
 * too often (#78). Whitelisted addresses are counted for nothing and never blocked.
 */
class IpGuard
{
    /** The block in force for the address, if any. */
    public function blockFor(string $ip): ?IpBlock
    {
        // A whitelisted address is never refused, even inside a blocked IPv6 range.
        if ($this->isWhitelisted($ip)) {
            return null;
        }

        return IpBlock::query()->inForce()->where('ip_address', self::subject($ip))->orderByDesc('blocked_until')->first();
    }

    /**
     * What is counted and blocked: an IPv4 address itself, or the /64 range an IPv6 address
     * belongs to. One household usually gets a whole IPv6 /64, so counting single IPv6
     * addresses would let an attacker move to a fresh address after every few failures.
     *
     * Two kinds of IPv6 address are not a household's own range: an IPv4 address written in
     * IPv6 form (::ffff:a.b.c.d) counts as that IPv4 address, and so does a Teredo tunnel
     * address (2001:0::/32): its /64 is shared by unrelated people and its port and flag bits
     * can be changed at will, but its last 32 bits are the client's real IPv4, inverted.
     */
    public static function subject(string $ip): string
    {
        $packed = @inet_pton($ip);
        if ($packed === false || strlen($packed) !== 16) {
            return $ip;
        }
        if (str_starts_with($packed, str_repeat("\0", 10)."\xff\xff")) {
            return (string) inet_ntop(substr($packed, 12));
        }
        if (str_starts_with($packed, "\x20\x01\x00\x00")) {
            return (string) inet_ntop(~substr($packed, 12));
        }

        return inet_ntop(substr($packed, 0, 8).str_repeat("\0", 8)).'/64';
    }

    public function isWhitelisted(string $ip): bool
    {
        $list = config('bms.ip_whitelist');

        return $list !== [] && IpUtils::checkIp($ip, $list);
    }

    /**
     * One failed log-in (or refused password link) from the address. The window rolls: the
     * failures counted are those of the last window_minutes, whenever the first one was.
     */
    public function recordFailure(string $ip): void
    {
        if ($this->isWhitelisted($ip)) {
            return;
        }

        $subject = self::subject($ip);
        $window = SecurityConfig::int('ip_block_window_minutes') * 60;
        $limit = SecurityConfig::int('ip_block_failures');

        $count = function () use ($subject, $window, $limit) {
            $key = 'ip-failures|'.$subject;
            $since = now()->getTimestamp() - $window;
            $times = array_values(array_filter((array) Cache::get($key, []), fn ($t) => $t > $since));
            $times[] = now()->getTimestamp();

            if (count($times) < $limit) {
                Cache::put($key, $times, $window);

                return;
            }

            Cache::forget($key);
            DB::transaction(function () use ($subject, $limit) {
                if (IpBlock::query()->inForce()->where('ip_address', $subject)->exists()) {
                    return;
                }
                IpBlock::query()->forceCreate([
                    'ip_address' => $subject,
                    'failures' => $limit,
                    'blocked_until' => now()->addHours(SecurityConfig::int('ip_block_hours')),
                ]);
            });
        };

        // One request at a time per address, so two failures at once cannot both create a block. A lock that
        // does not come free in time must not turn a failed log-in into an error page (#160): the failure is
        // then counted without it.
        try {
            Cache::lock('ip-guard|'.$subject, 10)->block(5, $count);
        } catch (LockTimeoutException $e) {
            report($e);
            $count();
        }
    }
}
