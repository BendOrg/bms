<?php

namespace Modules\Register\Http\Requests;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Contacts\LoginEmailRule;
use Modules\Core\Models\Contact;
use Modules\Core\Support\BendDate;
use Modules\Register\Models\CarerLink;
use Modules\Register\Models\LotOwner;
use Modules\Register\Models\Occupancy;

/**
 * A contact's own fields, as the Secretary and Treasurer add or edit them (#189). Not a form request: an
 * edit first finds the contact and refuses one whose data is being removed, and the rules depend on it.
 */
final class ContactRules
{
    /** Whether the contact has an unwithdrawn ownership that has not ended. */
    private static function ownsALot(Contact $contact): bool
    {
        $today = BendDate::todayString();

        return LotOwner::current()->where('contact_id', $contact->id)
            ->notEndedBy($today)->exists();
    }

    /** Whether saving this form makes a contact with a log-in an organisation, which ends the log-in (#447). */
    public static function endsLogin(Request $request, Contact $contact): bool
    {
        return $contact->hasLogin() && trim((string) $request->input('organisation_name')) !== '';
    }

    /** Why this user cannot make a contact with a log-in an organisation: only a system admin ends a log-in, and never their own. */
    private static function endLoginProblem(Request $request, Contact $contact): ?string
    {
        $actor = $request->user();

        return match (true) {
            $contact->is($actor) => 'You are logged in as this contact, so you cannot make it an organisation: add the organisation as a contact of its own.',
            ! $actor?->actsAsSystemAdmin() => 'This contact has a log-in, which an organisation cannot have: ask a system admin to make it an organisation, or add the organisation as a contact of its own.',
            default => null,
        };
    }

    /** Why the person cannot become an organisation: a carer link that has not ended, or a stay that has not. */
    private static function organisationProblem(Contact $contact): ?string
    {
        $today = BendDate::todayString();
        $linked = CarerLink::query()->whereNull('withdrawn_at')->notEndedBy($today)
            ->where(fn ($q) => $q->where('contact_id', $contact->id)->orWhere('carer_contact_id', $contact->id))
            ->exists();
        if ($linked) {
            return 'This contact has a carer or looks after someone, so it cannot be an organisation: end those links first, or add the organisation as a contact of its own.';
        }
        if (Occupancy::current()->where('contact_id', $contact->id)->notEndedBy($today)->exists()) {
            return 'This contact lives on a lot, so it cannot be an organisation: move them out first, or add the organisation as a contact of its own.';
        }

        return null;
    }

    /**
     * The contact's fields from the add or edit form, validated and tidied: names and text trimmed, blanks
     * as null, the email in lower case. An edit leaves alone any field the form did not send.
     *
     * @return array<string, mixed>
     */
    public static function validated(Request $request, ?Contact $contact): array
    {
        // An organisation, such as an agency, may have no contact person; a person needs both names. So does an
        // organisation that owns a lot today: its invoices go to that person.
        $organisation = $request->exists('organisation_name')
            ? trim((string) $request->input('organisation_name')) !== ''
            : (bool) $contact?->isOrganisation();
        $namesOptional = $organisation && ! ($contact !== null && self::ownsALot($contact));
        $nameRule = $namesOptional ? 'nullable' : 'required';
        $endsLogin = $contact !== null && self::endsLogin($request, $contact);
        $data = $request->validate([
            'organisation_name' => ['nullable', 'string', 'max:120', function (string $attribute, mixed $value, Closure $fail) use ($request, $contact, $endsLogin) {
                // The person behind an organisation logs in as themselves, so the contact's log-in ends with the save.
                $problem = $endsLogin ? self::endLoginProblem($request, $contact) : null;
                if ($problem !== null) {
                    $fail($problem);

                    return;
                }
                // An organisation never lives on a lot and has no carers, so a person who does cannot become one.
                if (trim((string) $value) !== '' && $contact !== null && ! $contact->isOrganisation()) {
                    $problem = self::organisationProblem($contact);
                    if ($problem !== null) {
                        $fail($problem);
                    }
                }
            }],
            'first_name' => [$nameRule, 'string', 'max:100'],
            'last_name' => [$nameRule, 'string', 'max:100'],
            // Contacts without a log-in may share an email; a log-in's email changes through ChangeLoginEmail.
            'email' => ['nullable', 'email', 'max:255', new LoginEmailRule($endsLogin ? null : $contact)],
            'phone' => ['nullable', 'string', 'max:50'],
            'mobile' => ['nullable', 'string', 'max:50'],
            'address' => ['nullable', 'string', 'max:500'],
            'address_for_service' => ['nullable', 'string', 'max:500'],
            'notes' => ['nullable', 'string', 'max:2000'],
        ], [
            'first_name.required' => 'A first name is needed.',
            'last_name.required' => 'A last name is needed.',
            'email.email' => 'Give a valid email address.',
        ]);

        $out = [];
        foreach (['first_name', 'last_name'] as $key) {
            $value = trim((string) ($data[$key] ?? ''));
            $out[$key] = $namesOptional && $value === '' ? null : $value;
        }
        // An edit leaves alone any field the form did not send.
        foreach (['organisation_name', 'email', 'phone', 'mobile', 'address', 'address_for_service', 'notes'] as $key) {
            if ($contact !== null && ! $request->exists($key)) {
                continue;
            }
            $value = trim((string) ($data[$key] ?? ''));
            // Emails are kept in lower case, as log-ins are.
            $out[$key] = $value === '' ? null : ($key === 'email' ? Str::lower($value) : $value);
        }

        if (! $namesOptional && ($out['first_name'] === '' || $out['last_name'] === '')) {
            throw ValidationException::withMessages(['first_name' => 'First and last name are needed.']);
        }

        return $out;
    }
}
