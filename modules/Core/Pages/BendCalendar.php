<?php

namespace Modules\Core\Pages;

/**
 * The shared Bend calendar, kept on another site and shown in a frame on the Calendar page. Its address is a
 * share link that opens the calendar for anyone who has it, so it lives in each site's .env and never in the code.
 */
final class BendCalendar
{
    /** The address to show, or null when none is set or it is not an https address. */
    public static function url(): ?string
    {
        $url = config('bms.calendar_url');

        return is_string($url) && str_starts_with($url, 'https://') && filter_var($url, FILTER_VALIDATE_URL) !== false ? $url : null;
    }

    /** The site it comes from, such as https://calendar.example, for the content security policy. */
    public static function origin(): ?string
    {
        $url = self::url();
        if ($url === null) {
            return null;
        }
        $port = parse_url($url, PHP_URL_PORT);

        return 'https://'.parse_url($url, PHP_URL_HOST).(is_int($port) ? ":{$port}" : '');
    }
}
