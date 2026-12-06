<?php

namespace Modules\Register\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Logins\InviteUser;
use Modules\Core\Models\Contact;

/**
 * Add contacts: many at once, one "first name, last name, email, level" per line. Every line is checked
 * before any contact is made. A level other than None gives a log-in and sends the invitation.
 */
class AddContactsController extends Controller
{
    public function create()
    {
        Gate::authorize('manage-logins');

        return view('register::contacts.add-many', ['levels' => AccessLevel::invitable()]);
    }

    public function store(Request $request, InviteUser $invite): RedirectResponse
    {
        Gate::authorize('manage-logins');

        $data = $request->validate(['batch' => ['required', 'string', 'max:20000']], ['batch.required' => 'Enter at least one contact.']);

        [$rows, $errors] = $this->parseBatch($data['batch']);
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
                if ($row['level'] === AccessLevel::None) {
                    $contact = new Contact;
                    $contact->forceFill(['first_name' => $row['first_name'], 'last_name' => $row['last_name'], 'email' => $row['email']]);
                    $contact->access_level = AccessLevel::None;
                    $contact->save();
                    $created[] = $contact;
                } else {
                    $created[] = $invite->create($row['first_name'], $row['last_name'], (string) $row['email'], $row['level'], $inviter);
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
                .implode(', ', $failed).'. Use Send a new password link on their page.');
        }

        return redirect('/contacts')->with('status', "{$added}, {$sent} invitation(s) sent.");
    }

    /**
     * Checks the whole batch. Returns the valid rows and the line-numbered problems.
     *
     * @return array{0: list<array{first_name: string, last_name: string, email: ?string, level: AccessLevel}>, 1: list<string>}
     */
    private function parseBatch(string $text): array
    {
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
        // contact would make the same person twice, so they are given a level on their own page instead. An
        // organisation shares its contact person's email, and never has a log-in, so it does not count.
        $logins = $emails === [] ? [] : Contact::query()->whereIn('login_email', $emails)->pluck('login_email')->map(fn ($e) => Str::lower($e))->all();
        $withoutLogin = $emails === [] ? collect() : Contact::current()->where('access_level', AccessLevel::None->value)->whereIn('email', $emails)
            ->where(fn ($q) => $q->whereNull('organisation_name')->orWhere('organisation_name', ''))
            ->orderBy('id')->get()->unique(fn (Contact $c) => Str::lower($c->email))->keyBy(fn (Contact $c) => Str::lower($c->email));

        $rows = [];
        $errors = [];
        $seen = [];
        foreach ($parsed as $n => $parts) {
            if (count($parts) !== 4) {
                $errors[] = "Line {$n}: expected first name, last name, email, level.";

                continue;
            }
            [$firstName, $lastName, $email, $levelText] = $parts;
            $email = Str::lower($email);
            $level = $this->levelFrom($levelText);

            $problems = [];
            if ($firstName === '' || $lastName === '' || mb_strlen($firstName) > 100 || mb_strlen($lastName) > 100) {
                $problems[] = 'give a first and last name of up to 100 characters each';
            }
            if ($level === null) {
                $problems[] = "the level '{$levelText}' is not one of: none, ".implode(', ', array_map(fn ($l) => $l->label(), AccessLevel::invitable()));
            }
            if ($email === '') {
                if ($level !== null && $level !== AccessLevel::None) {
                    $problems[] = 'a log-in needs an email';
                }
            } elseif (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
                $problems[] = 'the email address is not valid';
            } elseif ($level !== null && $level !== AccessLevel::None) {
                // Contacts without a log-in may share an email; a log-in's is its own.
                if (isset($seen[$email])) {
                    $problems[] = "the email {$email} is already on line {$seen[$email]}";
                } elseif (in_array($email, $logins, true)) {
                    $problems[] = "another log-in already uses {$email}";
                } elseif ($withoutLogin->has($email)) {
                    $problems[] = "{$email} belongs to {$withoutLogin[$email]->name}, who has no log-in: give them a level on their page instead";
                }
            }

            if ($problems !== []) {
                $errors[] = "Line {$n}: ".implode('; ', $problems).'.';

                continue;
            }
            if ($level !== AccessLevel::None) {
                $seen[$email] = $n;
            }
            $rows[] = ['first_name' => $firstName, 'last_name' => $lastName, 'email' => $email === '' ? null : $email, 'level' => $level];
        }

        return [$rows, $errors];
    }

    /** A level by its name in any case and spacing ("House-sitter", "house sitter"), or None by "none". */
    private function levelFrom(string $text): ?AccessLevel
    {
        $key = trim(preg_replace('/[^a-z0-9]+/', '_', Str::lower($text)), '_');

        foreach ([AccessLevel::None, ...AccessLevel::invitable()] as $level) {
            if ($key === $level->value) {
                return $level;
            }
        }

        return null;
    }
}
