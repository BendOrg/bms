<?php

namespace Modules\Core\Pages;

use Closure;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;

/**
 * What a person still has to set up, on the home page (#475). Each module adds its own items in its provider. An
 * item is only for someone who can do it, so the list can always be finished; once every item is done it is gone.
 */
class Checklist
{
    public function __construct(private readonly ModuleRegistry $modules) {}

    /** @var list<array{module: string, items: Closure, order: int}> */
    private array $contributions = [];

    /**
     * @param  string  $module  the key of a defined module, as its provider's KEY
     * @param  Closure(Contact): list<ChecklistItem>  $items
     */
    public function add(string $module, Closure $items, int $order = 100): void
    {
        $this->modules->mustHave($module, 'A contribution to the checklist');
        $this->contributions[] = ['module' => $module, 'items' => $items, 'order' => $order];
        usort($this->contributions, fn (array $a, array $b) => $a['order'] <=> $b['order']);
    }

    /**
     * The person's items, done ones included, or none at all once everything is done.
     *
     * @return list<ChecklistItem>
     */
    public function for(Contact $person): array
    {
        $items = [];
        foreach ($this->contributions as $contribution) {
            if ($this->modules->isOn($contribution['module'])) {
                $items = [...$items, ...($contribution['items'])($person)];
            }
        }

        return array_filter($items, fn (ChecklistItem $item): bool => ! $item->done) === [] ? [] : $items;
    }
}
