<?php

namespace Modules\Core\Pages;

/** One thing a person sets up once (#475): what it is, where to do it, and whether it is done. */
final readonly class ChecklistItem
{
    public function __construct(public string $text, public string $href, public bool $done) {}
}
