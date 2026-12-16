<?php

namespace Modules\Core\Console;

/** A backup failure whose message is fit for the audit trail; $detail (paths, the tool's own error) is for the log. */
final class BackupFailure extends \RuntimeException
{
    public function __construct(string $message, public readonly string $detail = '')
    {
        parent::__construct($message);
    }
}
