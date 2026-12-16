<?php

namespace Modules\Core\Access;

/**
 * The pages a leaving user may still reach: their own details, their own work hours and the like. Every other
 * page is refused (LeavingUserLimits), whatever a module's own gates say. Each module adds its own pages from
 * its service provider, by method and route URI, so a new page stays closed to leaving users until its module
 * opens it here. HEAD counts as GET.
 *
 *     $leaving->allow('GET', 'work-hours');
 */
class LeavingUserPages
{
    /** @var array<string, true> "METHOD uri" */
    private array $allowed = [];

    public function allow(string $method, string ...$uris): void
    {
        foreach ($uris as $uri) {
            $this->allowed[strtoupper($method).' '.$uri] = true;
        }
    }

    public function allows(string $method, ?string $uri): bool
    {
        $method = strtoupper($method) === 'HEAD' ? 'GET' : strtoupper($method);

        return $uri !== null && isset($this->allowed[$method.' '.$uri]);
    }

    /** @return list<array{0: string, 1: string}> every [method, uri] allowed */
    public function all(): array
    {
        return array_map(fn (string $pair) => explode(' ', $pair, 2), array_keys($this->allowed));
    }
}
