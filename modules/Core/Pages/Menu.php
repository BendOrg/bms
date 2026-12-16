<?php

namespace Modules\Core\Pages;

use Illuminate\Http\Request;
use InvalidArgumentException;
use Modules\Core\Models\Contact;
use Modules\Core\Modules\ModuleRegistry;

/**
 * The site menu. Core and each module add their own entries from their service providers; the layout only
 * draws what entries() hands it, and never names a module. An entry is a fold-out (Register, Work hours,
 * Admin), which any module may add items to, or a single link. Entries and the items in a fold-out show in
 * the order of their numbers.
 *
 *     // In a module's service provider:
 *     $menu->fold('workhours', 'Work hours', 50);
 *     $menu->add('workhours', new MenuItem('workhours', 'My hours', '/work-hours', pattern: 'work-hours*', order: 10));
 *     $menu->add('admin', new MenuItem('register', 'Changes by owners and residents', '/owner-changes', 'edit-register', order: 50,
 *         count: fn (Contact $user) => ..., countLabel: fn (int $n) => "{$n} owner or resident changes"));
 *     $menu->add(null, new MenuItem('register', 'Contacts', '/contacts', 'view-contacts', order: 20));   // a link of its own
 *
 * An item shows only while its module is switched on and to whoever has its ability; a fold-out with no
 * item left does not show. A count is asked for only once the person may see the item.
 */
class Menu
{
    /** @var array<string, array{label: string, order: int}> */
    private array $folds = [];

    /** @var array<string, list<MenuItem>> items by fold-out key; '' holds the links of their own */
    private array $items = [];

    public function fold(string $key, string $label, int $order): void
    {
        if ($key === '' || isset($this->folds[$key])) {
            throw new InvalidArgumentException("The menu already has a fold-out '{$key}', or the key is empty.");
        }
        $this->folds[$key] = ['label' => $label, 'order' => $order];
    }

    /** Adds items to a fold-out, or, with null, links of their own whose order places them among the fold-outs. */
    public function add(?string $fold, MenuItem ...$items): void
    {
        if ($fold !== null && ! isset($this->folds[$fold])) {
            throw new InvalidArgumentException("The menu has no fold-out '{$fold}'. Declare it with fold() first.");
        }
        foreach ($items as $item) {
            $this->items[$fold ?? ''][] = $item;
        }
    }

    /**
     * What the person sees, in order: fold-outs as ['kind' => 'fold', 'label', 'items', 'badge', 'badgeLabel'],
     * links as ['kind' => 'link', 'label', 'href', 'pattern']. Each item is ['label', 'href', 'pattern'].
     *
     * @return list<array<string, mixed>>
     */
    public function entries(Contact $user): array
    {
        $entries = [];
        foreach ($this->visible('', $user) as [$item, $href]) {
            $entries[] = ['order' => $item->order, 'kind' => 'link', 'label' => $item->label, 'href' => $href, 'pattern' => $item->pattern];
        }
        foreach ($this->folds as $key => $fold) {
            $items = [];
            $badge = 0;
            $badgeParts = [];
            foreach ($this->visible($key, $user) as [$item, $href]) {
                $count = $item->count === null ? 0 : ($item->count)($user);
                $items[] = ['label' => $item->label.($count > 0 ? " ({$count})" : ''), 'href' => $href, 'pattern' => $item->pattern];
                if ($count > 0) {
                    $badge += $count;
                    $badgeParts[] = $item->countLabel === null ? (string) $count : ($item->countLabel)($count);
                }
            }
            $entries[] = ['order' => $fold['order'], 'kind' => 'fold', 'label' => $fold['label'], 'items' => $items,
                'badge' => $badge, 'badgeLabel' => implode(', ', $badgeParts)];
        }
        // Stable: entries with the same number keep the order they were added in.
        usort($entries, fn (array $a, array $b) => $a['order'] <=> $b['order']);

        return array_map(function (array $entry) {
            unset($entry['order']);

            return $entry;
        }, $entries);
    }

    /** Whether the request is for a page of the fold-out (every item's page, whoever may see it), such as an Admin page. */
    public function isOnPageOf(string $fold, Request $request): bool
    {
        $patterns = [];
        foreach ($this->items[$fold] ?? [] as $item) {
            $patterns = [...$patterns, ...$item->patterns()];
        }

        return $patterns !== [] && $request->is(...$patterns);
    }

    /** @return list<MenuItem> every item added, in a fold-out or not; for tests and checks */
    public function all(): array
    {
        return array_merge(...array_values($this->items ?: [[]]));
    }

    /** @return list<array{0: MenuItem, 1: string}> the items of a fold-out the person may see, in order, with their address */
    private function visible(string $fold, Contact $user): array
    {
        $modules = app(ModuleRegistry::class);
        $items = $this->items[$fold] ?? [];
        usort($items, fn (MenuItem $a, MenuItem $b) => $a->order <=> $b->order);

        $out = [];
        foreach ($items as $item) {
            if (! $modules->isOn($item->module) || ($item->ability !== null && ! $user->can($item->ability))) {
                continue;
            }
            $href = is_string($item->href) ? $item->href : ($item->href)($user);
            if ($href !== null) {
                $out[] = [$item, $href];
            }
        }

        return $out;
    }
}
