{{-- A contact's log-in and its controls, which only a system admin has. The htmx controls swap this panel. --}}
@php $isAdmin = auth()->user()->isSystemAdmin(); $isSelf = $contact->is(auth()->user()); @endphp
<div id="login-{{ $contact->id }}" class="flex flex-col gap-2 text-sm">
    @if ($contact->isOrganisation())
        <p class="text-bend-soft">An organisation has no log-in: the person behind it logs in as themselves.</p>
    @elseif ($contact->hasLogin())
        <div class="flex flex-wrap items-center gap-2">
            <span>Log-in: {{ $contact->login->label() }}</span>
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
        @if ($isAdmin)
            <div class="flex flex-wrap items-center gap-2">
                @unless ($isSelf)
                    @if (! $contact->isSystemAdmin())
                        <form hx-patch="/contacts/{{ $contact->id }}/login" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                            <input type="hidden" name="login" value="system_admin">
                            <x-button variant="secondary" size="sm">Make a system admin</x-button>
                        </form>
                    @endif
                    @if ($contact->login !== \Modules\Core\Access\LoginKind::User)
                        <form hx-patch="/contacts/{{ $contact->id }}/login" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                            <input type="hidden" name="login" value="user">
                            <x-button variant="secondary" size="sm">Make a user</x-button>
                        </form>
                    @endif
                    <form hx-patch="/contacts/{{ $contact->id }}/login" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML"
                        hx-confirm="End {{ $contact->name }}'s log-in? They leave every access group.">
                        <input type="hidden" name="login" value="none">
                        <x-button variant="secondary" size="sm">End the log-in</x-button>
                    </form>
                @endunless
                @if ($contact->active)
                    @unless ($isSelf)
                        <form class="flex gap-1" hx-patch="/contacts/{{ $contact->id }}/switch-off" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                            <x-input name="reason" required maxlength="200" placeholder="Reason" aria-label="Reason for switching off {{ $contact->name }}" />
                            <x-button variant="secondary" size="sm">Switch off</x-button>
                        </form>
                    @endunless
                    <form hx-post="/contacts/{{ $contact->id }}/password-link" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                        <x-button variant="secondary" size="sm">Send a new password link</x-button>
                    </form>
                @else
                    <form hx-patch="/contacts/{{ $contact->id }}/switch-on" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML">
                        <x-button variant="secondary" size="sm">Switch on</x-button>
                    </form>
                @endif
            </div>
        @endif
    @else
        <p class="text-bend-soft">No log-in.@if ($contact->email === null) A log-in is by email, so add an email first.@endif</p>
        @if ($isAdmin && ! $isSelf)
            <form method="POST" action="/contacts/{{ $contact->id }}/login" class="flex flex-wrap items-end gap-2">
                @csrf
                @method('PATCH')
                <input type="hidden" name="login" value="user">
                <x-button variant="secondary">Give a log-in and send the invitation</x-button>
            </form>
        @endif
    @endif
    @if (! empty($error))<p class="text-red-700">{{ $error }}</p>@endif
</div>
