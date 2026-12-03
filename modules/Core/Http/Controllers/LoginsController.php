<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Mail\Invitation;
use Modules\Core\Mail\PasswordLink;

class LoginsController extends Controller
{
    public function index()
    {
        Gate::authorize('manage-logins');

        return view('core::logins.index', [
            'users' => User::query()->orderBy('name')->get(),
            'levels' => AccessLevel::cases(),
        ]);
    }

    public function invite(Request $request): RedirectResponse
    {
        Gate::authorize('manage-logins');

        $data = $request->validate(['batch' => ['required', 'string', 'max:20000']]);

        [$rows, $errors] = $this->parseBatch($data['batch']);
        if ($rows === [] && $errors === []) {
            $errors[] = 'Enter at least one person.';
        }
        if ($errors !== []) {
            throw ValidationException::withMessages(['batch' => $errors]);
        }

        $inviter = $request->user();

        $created = DB::transaction(function () use ($rows, $inviter) {
            $made = [];
            foreach ($rows as $row) {
                $user = new User;
                $user->name = $row['name'];
                $user->email = $row['email'];
                $user->password = Str::random(64);
                $user->access_level = $row['level'];
                $user->active = true;
                $user->invited_at = now();
                $user->save();

                AuditTrail::record('core', 'invite', "{$inviter->name} invited {$user->name} ({$user->email}) as {$row['level']->label()}.", $user, null, [
                    'email' => $user->email,
                    'access_level' => $row['level']->value,
                ]);

                $made[] = $user;
            }

            return $made;
        });

        $failed = [];
        foreach ($created as $user) {
            if (! $this->sendInvitation($user, $inviter)) {
                $failed[] = $user->email;
            }
        }

        if ($failed !== []) {
            return redirect('/logins')->with('warning', count($created).' log-ins created, but the invitation could not be sent to: '
                .implode(', ', $failed).'. Use Send a new password link on their row.');
        }

        return redirect('/logins')->with('status', count($created).' invitation(s) sent.');
    }

    public function passwordLink(Request $request, User $user)
    {
        Gate::authorize('manage-logins');
        abort_if($user->withdrawn_at !== null || ! $user->active, 422, 'This log-in is switched off or withdrawn, so it gets no link.');

        $neverUsed = $user->password_set_at === null;
        $actor = $request->user();
        $ok = $neverUsed ? $this->sendInvitation($user, $actor) : $this->sendNewLink($user);
        if ($ok) {
            if ($neverUsed) {
                $user->invited_at = now();
                $user->save();
                AuditTrail::record('core', 'invite_resent', "{$actor->name} sent {$user->name} ({$user->email}) a new invitation.", $user);
            } else {
                AuditTrail::record('core', 'password_link_sent', "{$actor->name} sent {$user->name} ({$user->email}) a new password link.", $user);
            }
        }

        if ($request->hasHeader('HX-Request')) {
            return view('core::logins._row', ['user' => $user->refresh(), 'levels' => AccessLevel::cases(),
                'error' => $ok ? null : 'The link could not be sent. Try again later.']);
        }

        return $ok
            ? redirect('/logins')->with('status', "A new password link was sent to {$user->email}.")
            : redirect('/logins')->with('warning', "The link could not be sent to {$user->email}. Try again later.");
    }

    /** Sends a new password link to someone who already has a password. A failure is audited, never thrown. */
    private function sendNewLink(User $user): bool
    {
        try {
            $token = Password::createToken($user);
            $url = route('password.set', ['token' => $token, 'email' => $user->email]);
            Mail::to($user->email)->send(new PasswordLink($user->name, $url, (int) config('bms.password_link_days')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'password_link_failed', "Password link mail to {$user->email} failed (".$e::class.').', $user);

            return false;
        }
    }

    /** Sends the one-time link now. A failure is audited and reported, never thrown. */
    private function sendInvitation(User $user, User $inviter): bool
    {
        try {
            $token = Password::createToken($user);
            $url = route('password.set', ['token' => $token, 'email' => $user->email]);
            Mail::to($user->email)->send(new Invitation($user->name, $inviter->name, $url, (int) config('bms.password_link_days')));

            return true;
        } catch (\Throwable $e) {
            AuditTrail::record('core', 'invite_mail_failed', "Invitation mail to {$user->email} failed (".$e::class.").", $user);

            return false;
        }
    }

    public function level(Request $request, User $user)
    {
        Gate::authorize('change-level', $user);

        $data = $request->validate(['access_level' => ['required', Rule::enum(AccessLevel::class)]]);
        $new = AccessLevel::from($data['access_level']);
        $old = $user->access_level;

        if ($new !== $old) {
            DB::transaction(function () use ($user, $new, $old, $request) {
                $user->access_level = $new;
                $user->save();
                AuditTrail::record('core', 'level_change', "{$request->user()->name} changed {$user->name} from {$old->label()} to {$new->label()}.", $user,
                    ['access_level' => $old->value], ['access_level' => $new->value]);
            });
        }

        return $this->rowOrBack($request, $user);
    }

    public function switchOff(Request $request, User $user)
    {
        Gate::authorize('manage-logins');
        abort_if($user->is($request->user()), 403, 'You cannot switch off your own log-in.');

        $validator = Validator::make($request->all(), ['reason' => ['required', 'string', 'max:200']], ['reason.required' => 'Give a reason for switching this log-in off.']);
        $validator->after(function ($v) use ($request) {
            if (trim((string) $request->input('reason')) === '') {
                $v->errors()->add('reason', 'Give a reason for switching this log-in off.');
            }
        });
        if ($validator->fails()) {
            if ($request->hasHeader('HX-Request')) {
                return view('core::logins._row', ['user' => $user, 'levels' => AccessLevel::cases(), 'error' => $validator->errors()->first('reason')]);
            }
            throw new ValidationException($validator);
        }

        $reason = trim($request->string('reason')->toString());

        if ($user->active) {
            DB::transaction(function () use ($user, $reason, $request) {
                $user->active = false;
                $user->save();
                AuditTrail::record('core', 'switch_off', Str::limit("{$request->user()->name} switched off {$user->name}'s log-in: {$reason}", 255, ''), $user,
                    ['active' => true], ['active' => false, 'reason' => $reason]);
            });
        }

        return $this->rowOrBack($request, $user);
    }

    public function switchOn(Request $request, User $user)
    {
        Gate::authorize('manage-logins');
        abort_if($user->withdrawn_at !== null, 422, 'A withdrawn log-in cannot be switched on.');

        if (! $user->active) {
            DB::transaction(function () use ($user, $request) {
                $user->active = true;
                $user->save();
                AuditTrail::record('core', 'switch_on', "{$request->user()->name} switched on {$user->name}'s log-in.", $user,
                    ['active' => false], ['active' => true]);
            });
        }

        return $this->rowOrBack($request, $user);
    }

    private function rowOrBack(Request $request, User $user)
    {
        if ($request->hasHeader('HX-Request')) {
            return view('core::logins._row', ['user' => $user->refresh(), 'levels' => AccessLevel::cases(), 'error' => null]);
        }

        return redirect('/logins');
    }

    /**
     * Checks the whole batch. Returns the valid rows and the line-numbered problems.
     *
     * @return array{0: list<array{name: string, email: string, level: AccessLevel}>, 1: list<string>}
     */
    private function parseBatch(string $text): array
    {
        $lines = preg_split('/\r\n|\r|\n/', $text);
        $rows = [];
        $errors = [];
        $seen = [];

        $parsed = [];
        foreach ($lines as $i => $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode(',', $line));
            $parsed[$i + 1] = $parts;
        }

        $emails = [];
        foreach ($parsed as $parts) {
            if (count($parts) >= 3) {
                $emails[] = Str::lower($parts[count($parts) - 2]);
            }
        }
        $existing = $emails === [] ? [] : User::query()->whereIn(DB::raw('LOWER(email)'), $emails)->pluck('email')->map(fn ($e) => Str::lower($e))->all();

        foreach ($parsed as $n => $parts) {
            if (count($parts) < 3) {
                $errors[] = "Line {$n}: expected Name, email, level.";

                continue;
            }
            $levelText = array_pop($parts);
            $email = Str::lower(array_pop($parts));
            $name = implode(', ', $parts);

            $problems = [];
            if ($name === '' || mb_strlen($name) > 255) {
                $problems[] = 'the name is missing or too long';
            }
            if (filter_var($email, FILTER_VALIDATE_EMAIL) === false || mb_strlen($email) > 255) {
                $problems[] = 'the email address is not valid';
            } elseif (isset($seen[$email])) {
                $problems[] = "the email {$email} is already on line {$seen[$email]}";
            } elseif (in_array($email, $existing, true)) {
                $problems[] = "{$email} is already a log-in";
            }
            $level = $this->levelFrom($levelText);
            if ($level === null) {
                $problems[] = "the level '{$levelText}' is not one of: ".implode(', ', array_map(fn ($l) => $l->label(), AccessLevel::cases()));
            }

            if ($problems !== []) {
                $errors[] = "Line {$n}: ".implode('; ', $problems).'.';

                continue;
            }
            $seen[$email] = $n;
            $rows[] = ['name' => $name, 'email' => $email, 'level' => $level];
        }

        return [$rows, $errors];
    }

    private function levelFrom(string $text): ?AccessLevel
    {
        $key = trim(preg_replace('/[^a-z0-9]+/', '_', Str::lower($text)), '_');

        foreach (AccessLevel::cases() as $level) {
            if ($key === $level->value) {
                return $level;
            }
        }

        return null;
    }
}
