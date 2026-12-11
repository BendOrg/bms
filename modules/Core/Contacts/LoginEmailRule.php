<?php

namespace Modules\Core\Contacts;

use Closure;
use Illuminate\Contracts\Validation\DataAwareRule;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Support\Str;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Models\Contact;

/**
 * The log-in rules for a form that sets a level or an email: a log-in needs an email, no two log-ins share
 * one, and an organisation contact never has a log-in. A contact without a log-in may share any email.
 *
 * The level, email and organisation name come from the form when it sends them, else from the contact
 * being edited (none for a new one). The database's unique login_email index backs this up.
 */
final class LoginEmailRule implements DataAwareRule, ValidationRule
{
    /** Runs on an empty email too, which is how "a log-in needs an email" is caught. */
    public bool $implicit = true;

    /** @var array<string, mixed> */
    private array $data = [];

    public function __construct(private ?Contact $contact = null) {}

    /** @param array<string, mixed> $data */
    public function setData(array $data): static
    {
        $this->data = $data;

        return $this;
    }

    public function validate(string $attribute, mixed $value, Closure $fail): void
    {
        $level = is_string($this->data['access_level'] ?? null) ? AccessLevel::tryFrom($this->data['access_level']) : null;
        $level ??= $this->contact?->access_level ?? AccessLevel::None;

        $email = array_key_exists('email', $this->data) ? $this->data['email'] : $this->contact?->email;

        $organisation = array_key_exists('organisation_name', $this->data)
            ? trim((string) $this->data['organisation_name']) !== ''
            : (bool) $this->contact?->isOrganisation();

        $problem = self::problem(is_string($email) ? $email : null, $level, $organisation, $this->contact?->id);
        if ($problem !== null) {
            $fail($problem);
        }
    }

    /** The reason a contact cannot have this level with this email, or null when it can. */
    public static function problem(?string $email, AccessLevel $level, bool $organisation, ?int $ignoreId = null): ?string
    {
        if ($level === AccessLevel::None) {
            return null;
        }
        if ($organisation) {
            return 'An organisation contact cannot have a log-in.';
        }
        $email = Str::lower(trim((string) $email));
        if ($email === '') {
            return 'A log-in needs an email.';
        }
        if (self::loginWithEmail($email, $ignoreId) !== null) {
            return 'Another log-in already uses this email.';
        }

        return null;
    }

    /** The log-in (level not None, not withdrawn) that uses this email, other than the one ignored. */
    public static function loginWithEmail(string $email, ?int $ignoreId = null): ?Contact
    {
        return Contact::query()
            ->where('login_email', Str::lower(trim($email)))
            ->when($ignoreId !== null, fn ($q) => $q->where('id', '!=', $ignoreId))
            ->first();
    }
}
