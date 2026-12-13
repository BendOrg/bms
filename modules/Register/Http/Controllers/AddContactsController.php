<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\LoginKind;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\AccessGroup;
use Modules\Core\Models\Contact;

/**
 * Add contacts: many at once, one "first name, last name, email, access groups" per line. The access groups
 * are one or more group keys separated by spaces, or none for a contact without a log-in. Every line is
 * checked before any contact is made. A line with access groups gives a user log-in in those groups and sends
 * the invitation, which only a system admin may do; lines without a log-in need add-contacts.
 */
class AddContactsController extends Controller
{
    public function create()
    {
        Gate::authorize('add-contacts');

        return view('register::contacts.add-many', ['groups' => AccessGroup::current()->orderBy('name')->get()]);
    }

    public function store(Request $request, InviteUser $invite): RedirectResponse
    {
        Gate::authorize('add-contacts');

        $data = $request->validate(['batch' => ['required', 'string', 'max:20000']], ['batch.required' => 'Enter at least one contact.']);

        [$rows, $errors] = $this->parseBatch($data['batch'], $request->user()->isSystemAdmin());
        if ($rows === [] && $errors === []) {
            $errors[] = 'Enter at least one contact.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['batch' => $errors]);
        }

        // All or nothing; the invitations go out once every contact has committed.
        $inviter = $request->user();
        $created = DB::transaction(function () use ($rows, $invite, $inviter) {
            $created = [];
            foreach ($rows as $row) {
                if ($row['groups'] === null) {
                    $contact = new Contact;
                    $contact->forceFill(['first_name' => $row['first_name'], 'last_name' => $row['last_name'], 'email' => $row['email']]);
                    $contact->login = LoginKind::None;
                    $contact->save();
                    $created[] = $contact;
                } else {
                    $created[] = $invite->create($row['first_name'], $row['last_name'], (string) $row['email'], $inviter, $row['groups']);
                }
            }

            return $created;
        });

        $failed = [];
        $sent = 0;
        foreach ($created as $contact) {
            if (! $contact->hasLogin()) {
                continue;
            }
            if ($invite->send($contact, $inviter)) {
                $sent++;
            } else {
                $failed[] = $contact->email;
            }
        }

        $added = count($created).' contact(s) added';
        if ($failed !== []) {
            return redirect('/contacts')->with('warning', "{$added}, but the invitation could not be sent to: "
                .implode(', ', $failed).'. Tell them to use Forgot your password? on the log-in page.');
        }

        return redirect('/contacts')->with('status', "{$added}, {$sent} invitation(s) sent.");
    }

    /**
     * Checks the whole batch. Returns the valid rows and the line-numbered problems.
     *
     * A row's groups are null for a contact without a log-in.
     *
     * @return array{0: list<array{first_name: string, last_name: string, email: ?string, groups: ?list<AccessGroup>}>, 1: list<string>}
     */
    private function parseBatch(string $text, bool $mayGiveLogins): array
    {
        $current = AccessGroup::current()->get()->keyBy('key');

        $parsed = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) as $i => $line) {
            if (trim($line) !== '') {
                $parsed[$i + 1] = array_map('trim', explode(',', $line));
            }
        }

        $emails = [];
        foreach ($parsed as $parts) {
            if (count($parts) === 4 && $parts[2] !== '') {
                $emails[] = Str::lower($parts[2]);
            }
        }
        // An email another log-in uses is refused. So is one a person without a log-in has: adding a second
        // contact would make the same person twice, so they are given a log-in on their own page instead. An
        // organisation shares its contact person's email, and never has a log-in, so it does not count.
        $logins = $emails === [] ? [] : Contact::query()->whereIn('login_email', $emails)->pluck('login_email')->map(fn ($e) => Str::lower($e))->all();
        $withoutLogin = $emails === [] ? collect() : Contact::current()->where('login', LoginKind::None->value)->whereIn('email', $emails)
            ->where(fn ($q) => $q->whereNull('organisation_name')->orWhere('organisation_name', ''))
            ->orderBy('id')->get()->unique(fn (Contact $c) => Str::lower($c->email))->keyBy(fn (Contact $c) => Str::lower($c->email));

        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($parsed as $n => $parts) {
            if (count($parts) !== 4) {
                $errors[] = "Line {$n}: expected first name, last name, email, access groups.";

                continue;
            }
            [$firstName, $lastName, $email, $groupText] = $parts;
            $email = Str::lower($email);
            $keys = array_values(array_unique(preg_split('/\s+/', Str::lower($groupText), -1, PREG_SPLIT_NO_EMPTY)));
            $unknown = array_values(array_filter($keys, fn (string $key) => ! $current->has($key)));
            // null: the line says nothing usable about the log-in.
            $login = match (true) {
                $keys === ['none'] => false,
                $keys === [] || in_array('none', $keys, true) => null,
                default => true,
            };

            $problems = [];
            if ($firstName === '' || $lastName === '' || mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
                $problems[] = 'give a first and last name of up to 100 characters each';
            }
            if ($login === null) {
                $problems[] = 'give the access groups, or none for no log-in';
            } elseif ($login && $unknown !== []) {
                $problems[] = implode('; ', array_map(fn (string $key) => "there is no access group '{$key}'", $unknown));
            } elseif ($login && ! $mayGiveLogins) {
                $problems[] = 'only a system admin can give a log-in';
            }
            if ($email === '') {
                if ($login === true) {
                    $problems[] = 'a log-in needs an email';
                }
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
                $problems[] = 'the email address is not valid';
            } elseif ($login === true) {
                // Contacts without a log-in may share an email; a log-in's is its own.
                if (isset($seen[$email])) {
                    $problems[] = "the email {$email} is already on line {$seen[$email]}";
                } elseif (in_array($email, $logins, true)) {
                    $problems[] = "another log-in already uses {$email}";
                } elseif ($withoutLogin->has($email)) {
                    $problems[] = "{$email} belongs to {$withoutLogin[$email]->name}, who has no log-in: give them a log-in on their page instead";
                }
            }

            if ($problems !== []) {
                $errors[] = "Line {$n}: ".implode('; ', $problems).'.';

                continue;
            }
            if ($login) {
                $seen[$email] = $n;
            }
            $rows[] = [
                'first_name' => $firstName,
                'last_name' => $lastName,
                'email' => $email === '' ? null : $email,
                'groups' => $login ? array_map(fn (string $key) => $current[$key], $keys) : null,
            ];
        }

        return [$rows, $errors];
    }
}
