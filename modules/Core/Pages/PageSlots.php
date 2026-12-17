<?php

namespace Modules\Core\Pages;

use Closure;
use Illuminate\Support\HtmlString;
use Modules\Core\Modules\ModuleRegistry;

/**
 * Places on a module's page where other modules show their own facts: the lot page's households, its owners,
 * My details' homes and the like. The host page names the slot and hands over what it knows (the context);
 * a module adds its view to the slot from its service provider. The host never names the module.
 *
 *     // In WorkHoursServiceProvider::boot():
 *     $slots->add('register.lot.household', self::KEY, 'workhours::lot.household-hours',
 *         fn (array $context) => ['hours' => ...]);   // null: nothing to show here
 *
 *     In the view: @pageSlot('register.lot.household', ['household' => $household])
 *
 * A contribution shows only while its module is switched on. Its data closure gets the context and returns
 * the view's extra data, or null to show nothing (the viewer may not see it, or there is nothing to show);
 * the view gets the context and that data. Contributions show in the order they were added.
 */
class PageSlots
{
    /** @var array<string, list<array{module: string, view: string, data: ?Closure}>> */
    private array $slots = [];

    /**
     * @param  string  $module  the key of a defined module, as its provider's KEY: a typo throws here, not when the page is drawn (#137)
     * @param  ?Closure(array<string, mixed>): ?array<string, mixed>  $data
     */
    public function add(string $slot, string $module, string $view, ?Closure $data = null): void
    {
        app(ModuleRegistry::class)->mustHave($module, "A contribution to the page slot '{$slot}'");
        $this->slots[$slot][] = ['module' => $module, 'view' => $view, 'data' => $data];
    }

    /** Whether any module that is switched on adds to the slot. */
    public function has(string $slot): bool
    {
        $modules = app(ModuleRegistry::class);
        foreach ($this->slots[$slot] ?? [] as $contribution) {
            if ($modules->isOn($contribution['module'])) {
                return true;
            }
        }

        return false;
    }

    /** @param  array<string, mixed>  $context */
    public function render(string $slot, array $context = []): HtmlString
    {
        $modules = app(ModuleRegistry::class);
        $html = '';
        foreach ($this->slots[$slot] ?? [] as $contribution) {
            if (! $modules->isOn($contribution['module'])) {
                continue;
            }
            $data = $contribution['data'] === null ? [] : ($contribution['data'])($context);
            if ($data === null) {
                continue;
            }
            $html .= view($contribution['view'], [...$context, ...$data])->render();
        }

        return new HtmlString($html);
    }
}
