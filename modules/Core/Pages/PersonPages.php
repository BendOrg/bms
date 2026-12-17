<?php

namespace Modules\Core\Pages;

use Closure;
use LogicException;

/**
 * Where a person's pages live, so Core can link to them without naming the module that draws them (#131). The
 * register adds both from its service provider:
 *
 *     $pages->ownPageIs(fn () => route('register.me', [], false));
 *     $pages->contactPageIs(fn (int $id) => route('register.contacts.show', $id, false));
 *
 * Core's own pages (two-step log-in, the log-in email) go back to the person's own page, and its lists of people
 * (access groups, removals) link each name to the contact's page. With no module to draw them, the own page is
 * the home page and a name is shown without a link.
 */
class PersonPages
{
    /** @var ?Closure(): string */
    private ?Closure $own = null;

    /** @var ?Closure(int): string */
    private ?Closure $contact = null;

    /** @param  Closure(): string  $url  the address of the signed-in person's own page (My details) */
    public function ownPageIs(Closure $url): void
    {
        if ($this->own !== null) {
            throw new LogicException('A module already draws the person\'s own page.');
        }
        $this->own = $url;
    }

    /** @param  Closure(int): string  $url  the address of a contact's page, by the contact's id */
    public function contactPageIs(Closure $url): void
    {
        if ($this->contact !== null) {
            throw new LogicException('A module already draws the contact\'s page.');
        }
        $this->contact = $url;
    }

    /** The signed-in person's own page, or the home page while no module draws one. */
    public function own(): string
    {
        return $this->own !== null ? ($this->own)() : '/';
    }

    /** The contact's page, or null while no module draws one. */
    public function contact(int $id): ?string
    {
        return $this->contact !== null ? ($this->contact)($id) : null;
    }
}
