<tr id="login-{{ $user->id }}" class="border-t border-slate-200 align-top">
    <td class="px-3 py-2">{{ $user->name }}</td>
    <td class="px-3 py-2">{{ $user->email }}</td>
    <td class="px-3 py-2">
        @can('change-level', $user)
            <form hx-patch="/logins/{{ $user->id }}/level" hx-trigger="change" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <select name="access_level" class="rounded border border-slate-300 px-2 py-1" aria-label="Level for {{ $user->name }}">
                    @foreach ($levels as $level)
                        <option value="{{ $level->value }}" @selected($user->access_level === $level)>{{ $level->label() }}</option>
                    @endforeach
                </select>
            </form>
        @else
            {{ $user->access_level->label() }}
        @endcan
    </td>
    <td class="px-3 py-2">
        @if ($user->withdrawn_at !== null)
            Withdrawn
        @elseif ($user->active)
            On
            @if (! $user->is(auth()->user()))
                <form class="mt-1 flex gap-1" hx-patch="/logins/{{ $user->id }}/switch-off" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                    <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for switching off {{ $user->name }}" class="rounded border border-slate-300 px-2 py-1">
                    <button type="submit" class="rounded border border-slate-300 px-2 py-1">Switch off</button>
                </form>
            @endif
        @else
            Off
            <form class="mt-1" hx-patch="/logins/{{ $user->id }}/switch-on" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <button type="submit" class="rounded border border-slate-300 px-2 py-1">Switch on</button>
            </form>
        @endif
        @if ($user->invited_at !== null && $user->password_set_at === null && $user->withdrawn_at === null)
            <form class="mt-1" hx-post="/logins/{{ $user->id }}/resend" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <button type="submit" class="rounded border border-slate-300 px-2 py-1">Resend invitation</button>
            </form>
        @endif
        @if (! empty($error))<p class="mt-1 text-sm text-red-700">{{ $error }}</p>@endif
    </td>
</tr>
