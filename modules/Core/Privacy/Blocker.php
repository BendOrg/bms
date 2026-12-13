<?php

namespace Modules\Core\Privacy;

/** Something that stops a person's data being removed now, and what to do about it. */
final class Blocker
{
    public function __construct(
        public readonly string $key,
        public readonly string $message,
        public readonly string $wayThrough,
        public readonly ?string $link = null,
    ) {}
}
