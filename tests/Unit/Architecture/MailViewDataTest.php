<?php

use Illuminate\Mail\Mailable;
use Illuminate\Support\Str;

it('gives no mail view a name that a public property of the mail already has: the property would win (#452)', function () {
    $clashes = [];
    $checked = 0;
    foreach (glob(dirname(__DIR__, 3).'/modules/*/Mail/*.php') ?: [] as $file) {
        $class = 'Modules\\'.str_replace(['/', '.php'], ['\\', ''], Str::after($file, '/modules/'));
        if (! is_subclass_of($class, Mailable::class)) {
            continue;
        }
        $checked++;
        $own = array_filter((new ReflectionClass($class))->getProperties(ReflectionProperty::IS_PUBLIC), fn ($p) => $p->getDeclaringClass()->getName() === $class);
        preg_match_all("/^\s+'(\w+)' =>/m", Str::after((string) file_get_contents($file), 'with: ['), $keys);
        foreach (array_intersect($keys[1], array_map(fn ($p) => $p->getName(), $own)) as $name) {
            $clashes[] = "{$class}: {$name}";
        }
    }

    expect($clashes)->toBe([])->and($checked)->toBeGreaterThan(10);
});
