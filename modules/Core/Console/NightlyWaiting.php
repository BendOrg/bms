<?php

namespace Modules\Core\Console;

use Carbon\CarbonInterface;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Modules\Core\Policies\PolicyRegistry;
use Modules\Core\Settings\PolicySettings;
use Modules\Core\Settings\SettingRegistry;

/**
 * A nightly job that cannot run yet because the first version of its policy is not in effect (#337). That is
 * how a new site starts, not a failure: the job says so, ends without an error (so the failure mail to
 * bms.ops_email is not sent), logs a warning, and the Admin pages show it until the job next runs properly.
 * A missing setting in a version that is in effect is still a failure, and still mails.
 *
 * The note is kept in the cache for two days, so it goes by itself if the job stops running.
 */
final class NightlyWaiting
{
    private const CACHE_KEY = 'bms.nightly_waiting';

    private const KEEP_HOURS = 48;

    /** What the job waits for when no version of the setting's policy is in effect on $today yet; null when one is. */
    public static function forFirstPolicy(string $settingKey, CarbonInterface $today): ?string
    {
        $from = app(PolicySettings::class)->firstInEffectFrom($settingKey);
        if ($from !== null && $from <= $today->toDateString()) {
            return null;
        }
        $title = app(PolicyRegistry::class)->find(app(SettingRegistry::class)->find($settingKey)->policy)->title;

        return $from === null
            ? "Waiting for the first {$title}: no version of it has been accepted yet."
            : "Waiting for the first {$title}: its first version comes into effect on {$from}.";
    }

    public static function record(string $job, string $message): void
    {
        Log::warning("Nightly job {$job} did not run: {$message}");
        $all = self::all();
        $all[$job] = ['message' => $message, 'at' => now()->format('Y-m-d H:i')];
        Cache::put(self::CACHE_KEY, $all, now()->addHours(self::KEEP_HOURS));
    }

    public static function clear(string $job): void
    {
        $all = self::all();
        if (array_key_exists($job, $all)) {
            unset($all[$job]);
            Cache::put(self::CACHE_KEY, $all, now()->addHours(self::KEEP_HOURS));
        }
    }

    /** @return array<string, array{message: string, at: string}> by job */
    public static function all(): array
    {
        $all = Cache::get(self::CACHE_KEY);

        return is_array($all) ? $all : [];
    }
}
