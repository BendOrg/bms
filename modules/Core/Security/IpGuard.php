<?php

namespace Modules\Core\Security;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\RateLimiter;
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
        return IpBlock::query()->inForce()->where('ip_address', $ip)->orderByDesc('blocked_until')->first();
    }

    public function isWhitelisted(string $ip): bool
    {
        $list = config('bms.ip_whitelist');

        return $list !== [] && IpUtils::checkIp($ip, $list);
    }

    /** One failed log-in (or refused password link) from the address. */
    public function recordFailure(string $ip): void
    {
        if ($this->isWhitelisted($ip)) {
            return;
        }

        $key = 'ip-failures|'.$ip;
        $failures = (int) config('bms.ip_block_failures');
        RateLimiter::hit($key, (int) config('bms.ip_block_window_minutes') * 60);
        if (RateLimiter::attempts($key) < $failures) {
            return;
        }

        RateLimiter::clear($key);
        DB::transaction(function () use ($ip, $failures) {
            if ($this->blockFor($ip) !== null) {
                return;
            }
            IpBlock::query()->create([
                'ip_address' => $ip,
                'failures' => $failures,
                'blocked_until' => now()->addHours((int) config('bms.ip_block_hours')),
            ]);
        });
    }
}
