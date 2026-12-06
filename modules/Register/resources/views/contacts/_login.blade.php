{{-- A contact's log-in and its controls. The htmx controls swap this panel. --}}
<div id="login-{{ $contact->id }}" class="flex flex-col gap-2 text-sm">
    @if ($contact->isOrganisation())
        <p class="text-bend-soft">An organisation has no log-in: the person behind it logs in as themselves.</p>
    @elseif ($contact->hasLogin())
        <div class="flex flex-wrap items-center gap-2">
            @can('change-level', $contact)
                <form hx-patch="/contacts/{{ $contact->id }}/level" hx-trigger="change" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                    <x-input type="select" name="access_level" aria-label="Level for {{ $contact->name }}">
                        @foreach (\Modules\Core\Access\AccessLevel::logins() as $level)
                            <option value="{{ $level->value }}" @selected($contact->access_level === $level)>{{ $level->label() }}</option>
                        @endforeach
                    </x-input>
                </form>
            @else
                <span>Level: {{ $contact->access_level->label() }}</span>
            @endcan
            <span>signs in with {{ $contact->email }}</span>
            @if ($contact->active)
                <x-badge kind="signed">On</x-badge>
            @else
                <x-badge kind="warn">Switched off</x-badge>
            @endif
            @if ($contact->password_set_at === null)
                <x-badge kind="warn">invitation not yet used</x-badge>
            @endif
        </div>
        @can('manage-logins')
            <div class="flex flex-wrap items-center gap-2">
                @if ($contact->active)
                    @if (! $contact->is(auth()->user()))
                        <form class="flex gap-1" hx-patch="/contacts/{{ $contact->id }}/switch-off" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                            <x-input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for switching off {{ $contact->name }}" />
                            <x-button variant="secondary" size="sm">Switch off</x-button>
                        </form>
                    @endif
                    <form hx-post="/contacts/{{ $contact->id }}/password-link" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                        <x-button variant="secondary" size="sm">Send a new password link</x-button>
                    </form>
                @else
                    <form hx-patch="/contacts/{{ $contact->id }}/switch-on" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                        <x-button variant="secondary" size="sm">Switch on</x-button>
                    </form>
                @endif
            </div>
        @endcan
    @else
        <p class="text-bend-soft">No log-in.@if ($contact->email === null) A log-in is by email, so add an email first.@endif</p>
        @can('change-level', $contact)
            <form method="POST" action="/contacts/{{ $contact->id }}/level" class="flex flex-wrap items-end gap-2">
                @csrf
                @method('PATCH')
                <x-input type="select" label="Level" name="access_level" required>
                    @foreach (\Modules\Core\Access\AccessLevel::invitable() as $level)
                        <option value="{{ $level->value }}" @selected(old('access_level', 'neighbour') === $level->value)>{{ $level->label() }}</option>
                    @endforeach
                </x-input>
                <x-button variant="secondary">Give a log-in and send the invitation</x-button>
            </form>
        @endcan
    @endif
    @if (! empty($error))<p class="text-red-700">{{ $error }}</p>@endif
</div>
