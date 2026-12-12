<?php

namespace Modules\Core\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Modules\Core\Modules\ModuleRegistry;
use Symfony\Component\HttpFoundation\Response;

/** Answers 404 while the named module is switched off: `module:<key>`. */
class ModuleOn
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    public function handle(Request $request, Closure $next, string $key): Response
    {
        abort_unless($this->modules->isOn($key), 404);

        return $next($request);
    }
}
