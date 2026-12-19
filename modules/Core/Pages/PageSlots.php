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
 * the view gets the context and that data. Contributions show by their order (lower first, 100 when not given),
 * those of equal order as they were added.
 */
class PageSlots
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    /** @var array<string, list<array{module: string, view: string, data: ?Closure, order: int}>> */
    private array $slots = [];

    /**
     * @param  string  $module  the key of a defined module, as its provider's KEY: a typo throws here, not when the page is drawn (#137)
     * @param  ?Closure(array<string, mixed>): ?array<string, mixed>  $data
     */
    public function add(string $slot, string $module, string $view, ?Closure $data = null, int $order = 100): void
    {
        $this->modules->mustHave($module, "A contribution to the page slot '{$slot}'");
        $this->slots[$slot][] = ['module' => $module, 'view' => $view, 'data' => $data, 'order' => $order];
        // A stable sort: contributions of equal order keep the order they were added in.
        usort($this->slots[$slot], fn (array $a, array $b) => $a['order'] <=> $b['order']);
    }

    /** Whether any module that is switched on adds to the slot. */
    public function has(string $slot): bool
    {
        foreach ($this->slots[$slot] ?? [] as $contribution) {
            if ($this->modules->isOn($contribution['module'])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Like render, but null when nothing shows: every contribution returned null, or its module is off, or there
     * is none. For a card that should not appear empty.
     *
     * @param  array<string, mixed>  $context
     */
    public function renderIfAny(string $slot, array $context = []): ?HtmlString
    {
        $html = $this->render($slot, $context);

        return trim((string) $html) === '' ? null : $html;
    }

    /** @param  array<string, mixed>  $context */
    public function render(string $slot, array $context = []): HtmlString
    {
        $html = '';
        foreach ($this->slots[$slot] ?? [] as $contribution) {
            if (! $this->modules->isOn($contribution['module'])) {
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
