<?php

namespace Modules\Core\Logins;

use Illuminate\Http\RedirectResponse;

/** Where a log-in lands once it is complete, after the password or after the two-step code. */
final class Landing
{
    /** The page asked for, but a partial is a fragment for htmx, never a page to land on. */
    public static function after(mixed $intended): RedirectResponse
    {
        $intended = is_string($intended) && $intended !== '' ? $intended : '/';
        $path = parse_url($intended, PHP_URL_PATH) ?: '/';

        return redirect(str_starts_with($path, '/partials/') ? '/' : $intended);
    }
}
