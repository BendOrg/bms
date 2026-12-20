<?php

namespace Modules\WorkHours\Import;

/** A place in the new tree: focus group, team, project, task. */
final readonly class TaskPath
{
    public function __construct(
        public string $focusGroup,
        public ?string $team = null,
        public ?string $project = null,
        public ?string $task = null,
    ) {}

    /** Unique and stable per path; names holding any separator cannot collide. */
    public function key(): string
    {
        return json_encode([$this->focusGroup, $this->team, $this->project, $this->task], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
    }
}
