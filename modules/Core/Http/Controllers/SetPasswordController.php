<?php

namespace Modules\Core\Http\Controllers;

use App\Http\Controllers\Controller;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Modules\Core\Access\AccessLevel;
use Modules\Core\Audit\AuditTrail;
use Modules\Core\Models\Contact;

class SetPasswordController extends Controller
{
    public function __construct(private AuditTrail $audit) {}

    public function show(Request $request, string $token)
    {
        return view('core::auth.set-password', ['token' => $token, 'email' => (string) $request->query('email')]);
    }

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'token' => ['required', 'string'],
            'email' => ['required', 'string', 'email'],
            'password' => ['required', 'string', 'min:'.config('bms.password_min_length'), 'max:72', 'confirmed'],
        ]);

        $status = Password::reset(
            // Only a log-in gets a password: contacts without one may share its email.
            ['email' => $data['email'], 'token' => $data['token'], 'password' => $data['password'],
                'login' => fn ($query) => $query->whereNull('withdrawn_at')->where('access_level', '!=', AccessLevel::None->value)],
            function (Contact $user, string $password): void {
                $user->password = $password;
                $user->password_set_at = now();
                $user->setRememberToken(Str::random(60));
                $user->save();
                $this->audit->record('core', 'password_set', "{$user->name} set a password from a one-time link.", $user);
            },
        );

        if ($status !== Password::PASSWORD_RESET) {
            $this->audit->record('core', 'password_link_refused', "One-time password link refused for {$data['email']} ({$status}).");

            throw ValidationException::withMessages([
                'email' => 'This link has already been used, has expired, or is not valid. Ask the secretary for a new one.',
            ]);
        }

        return redirect('/login')->with('status', 'Your password is set. You can log in now.');
    }
}
