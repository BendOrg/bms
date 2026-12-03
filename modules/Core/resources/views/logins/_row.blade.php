<tr id="login-{{ $user->id }}">
    <td>{{ $user->name }}</td>
    <td>{{ $user->email }}</td>
    <td>
        @can('change-level', $user)
            <form hx-patch="/logins/{{ $user->id }}/level" hx-trigger="change" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <select name="access_level" class="rounded-lg border border-bend-line px-2 py-1" aria-label="Level for {{ $user->name }}">
                    @foreach ($levels as $level)
                        <option value="{{ $level->value }}" @selected($user->access_level === $level)>{{ $level->label() }}</option>
                    @endforeach
                </select>
            </form>
        @else
            {{ $user->access_level->label() }}
        @endcan
    </td>
    <td>
        @if ($user->withdrawn_at !== null)
            <x-badge kind="muted">Withdrawn</x-badge>
        @elseif ($user->active)
            <x-badge kind="signed">On</x-badge>
            @if (! $user->is(auth()->user()))
                <form class="mt-1 flex gap-1" hx-patch="/logins/{{ $user->id }}/switch-off" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                    <input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for switching off {{ $user->name }}" class="rounded-lg border border-bend-line px-2 py-1">
                    <x-button variant="secondary" class="px-2 py-1">Switch off</x-button>
                </form>
            @endif
        @else
            <x-badge kind="warn">Off</x-badge>
            <form class="mt-1" hx-patch="/logins/{{ $user->id }}/switch-on" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <x-button variant="secondary" class="px-2 py-1">Switch on</x-button>
            </form>
        @endif
        @if ($user->active && $user->withdrawn_at === null)
            <form class="mt-1" hx-post="/logins/{{ $user->id }}/password-link" hx-target="#login-{{ $user->id }}" hx-swap="outerHTML">
                <x-button variant="secondary" class="px-2 py-1">Send a new password link</x-button>
            </form>
        @endif
        @if (! empty($error))<p class="mt-1 text-sm text-red-700">{{ $error }}</p>@endif
    </td>
</tr>
