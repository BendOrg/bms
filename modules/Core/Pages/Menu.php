<?php

namespace Modules\Core\Pages;

use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use InvalidArgumentException;
use Modules\Core\Access\LeavingUserPages;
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
 *     $menu->add('workhours', new MenuItem('workhours', 'My hours', 'wh.my-hours', pattern: 'wh.*', order: 10));
 *     $menu->add('admin', new MenuItem('register', 'Changes by owners and residents', 'register.owner-changes.index', 'edit-register',
 *         pattern: 'register.owner-changes.*', order: 50,
 *         count: fn (Contact $user) => ..., countLabel: fn (int $n) => "{$n} owner or resident changes"));
 *     $menu->add(null, new MenuItem('register', 'Contacts', 'register.contacts.index', 'view-contacts', pattern: 'register.contacts.*', order: 20));   // a link of its own
 *
 * Items name their page by route name, and light up on the route names their pattern matches (#223).
 *
 * An item shows only while its module is switched on and to whoever has its ability; a fold-out with no
 * item left does not show. A leaving user sees only the items whose page LeavingUserPages lets them open (#417). A count is asked for only once the person may see the item.
 */
class Menu
{
    public function __construct(private readonly ModuleRegistry $modules, private readonly LeavingUserPages $leaving) {}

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
     * What the person sees on the page of the route name, in order: fold-outs as ['kind' => 'fold', 'label',
     * 'items', 'current', 'badge', 'badgeLabel'], links as ['kind' => 'link', 'label', 'href', 'current'].
     * Each item is ['label', 'href', 'current'].
     *
     * @return list<array<string, mixed>>
     */
    public function entries(Contact $user, ?string $routeName = null): array
    {
        $visible = ['' => $this->visible('', $user)];
        foreach (array_keys($this->folds) as $key) {
            $visible[$key] = $this->visible($key, $user);
        }
        // One item lights up on a page: of those that match it, the one that fits it most closely.
        $lit = null;
        $closest = null;
        foreach ($visible as $list) {
            foreach ($list as [$item]) {
                $closeness = $item->closeness($routeName);
                if ($closeness !== null && ($closest === null || $closeness > $closest)) {
                    [$lit, $closest] = [$item, $closeness];
                }
            }
        }

        $entries = [];
        foreach ($visible[''] as [$item, $href]) {
            $entries[] = ['order' => $item->order, 'kind' => 'link', 'label' => $item->label, 'href' => $href, 'current' => $item === $lit];
        }
        foreach ($this->folds as $key => $fold) {
            $items = [];
            $badge = 0;
            $badgeParts = [];
            foreach ($visible[$key] as [$item, $href]) {
                $count = $item->count === null ? 0 : ($item->count)($user);
                $items[] = ['label' => $item->label.($count > 0 ? " ({$count})" : ''), 'href' => $href, 'current' => $item === $lit];
                if ($count > 0) {
                    $badge += $count;
                    $badgeParts[] = $item->countLabel === null ? (string) $count : ($item->countLabel)($count);
                }
            }
            $entries[] = ['order' => $fold['order'], 'kind' => 'fold', 'label' => $fold['label'], 'items' => $items,
                'current' => in_array(true, array_column($items, 'current'), true),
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
        $route = $request->route();
        $routeName = $route instanceof Route ? $route->getName() : null;
        foreach ($this->items[$fold] ?? [] as $item) {
            if ($item->matches($routeName)) {
                return true;
            }
        }

        return false;
    }

    /** @return list<MenuItem> every item added, in a fold-out or not; for tests and checks */
    public function all(): array
    {
        return array_merge(...array_values($this->items ?: [[]]));
    }

    /** @return list<array{0: MenuItem, 1: string}> the items of a fold-out the person may see, in order, with their address */
    private function visible(string $fold, Contact $user): array
    {
        $items = $this->items[$fold] ?? [];
        usort($items, fn (MenuItem $a, MenuItem $b) => $a->order <=> $b->order);

        $out = [];
        foreach ($items as $item) {
            if (! $this->modules->isOn($item->module) || ($item->ability !== null && ! $user->can($item->ability))) {
                continue;
            }
            $href = $item->href($user);
            if ($href === null) {
                continue;
            }
            // An item with no ability would still show to a leaving user, whose page the guard then refuses.
            if ($user->isLeavingUser() && ! $this->leaving->allows('GET', ltrim((string) parse_url($href, PHP_URL_PATH), '/'))) {
                continue;
            }
            $out[] = [$item, $href];
        }

        return $out;
    }
}
