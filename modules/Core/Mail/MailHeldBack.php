<?php

namespace Modules\Core\Mail;

use RuntimeException;

/** Staging would have mailed someone who is not on its list of reviewers, so the mail was not sent (#430). */
class MailHeldBack extends RuntimeException {}
