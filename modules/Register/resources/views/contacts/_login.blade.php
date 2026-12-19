{{-- A contact's log-in, its access groups, and its controls, which only a system admin has. The htmx controls swap this panel.
     LoginPanelComposer adds $isAdmin, $isSelf, $canSeeGroups, $ordinaryLogin, $waitingEmail, $confirmedElsewhere and $accessGroupChoices. --}}
<div id="login-{{ $contact->id }}" class="flex flex-col gap-2 text-sm">
    @if ($contact->isOrganisation())
        <p class="text-muted">An organisation has no log-in: the person behind it logs in as themselves.</p>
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
        <p>Access groups:
            @forelse ($contact->accessGroups as $accessGroup)
                @if ($canSeeGroups)
                    <a href="{{ route('core.access-groups.show', $accessGroup->key, false) }}">{{ $accessGroup->name }}</a>{{ $loop->last ? '' : ',' }}
                @else
                    {{ $accessGroup->name }}{{ $loop->last ? '' : ',' }}
                @endif
            @empty
                <span class="text-muted">none</span>
            @endforelse
        </p>
        @if ($waitingEmail !== null)
            <p>Waiting for them to confirm: a change of their log-in email to {{ $waitingEmail['new'] }}, asked @datetime($waitingEmail['asked_at']). It counts once they confirm it there with their password.</p>
        @endif
        @include('core::two-step._status', ['resetAction' => route('register.contacts.two-step.reset', $contact, false)])
        @if ($isAdmin)
            <div class="flex flex-wrap items-center gap-2">
                @unless ($isSelf)
                    @if (! $contact->isSystemAdmin())
                        <form method="POST" action="{{ route('register.contacts.login.flag', $contact, false) }}" hx-post="{{ route('register.contacts.login.flag', $contact, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML" hx-disabled-elt="find button">
                            @csrf
                            <input type="hidden" name="login" value="system_admin">
                            <x-button variant="secondary" size="sm">Make a system admin</x-button>
                        </form>
                    @endif
                    @unless ($ordinaryLogin)
                        <form method="POST" action="{{ route('register.contacts.login.flag', $contact, false) }}" hx-post="{{ route('register.contacts.login.flag', $contact, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML" hx-disabled-elt="find button">
                            @csrf
                            <input type="hidden" name="login" value="user">
                            <x-button variant="secondary" size="sm">Make a user</x-button>
                        </form>
                    @endunless
                    <form method="POST" action="{{ route('register.contacts.login.flag', $contact, false) }}" hx-post="{{ route('register.contacts.login.flag', $contact, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML"
                        hx-confirm="End {{ $contact->name }}'s log-in? They leave every access group." hx-disabled-elt="find button">
                        @csrf
                        <input type="hidden" name="login" value="none">
                        <x-button variant="secondary" size="sm">End the log-in</x-button>
                    </form>
                @endunless
                @if ($contact->active)
                    @unless ($isSelf)
                        <x-dialog id="switch-off-{{ $contact->id }}" title="Switch off {{ $contact->name }}" trigger="Switch off" button>
                            <form method="POST" action="{{ route('register.contacts.switch-off', $contact->id, false) }}" class="flex flex-col gap-3" hx-patch="{{ route('register.contacts.switch-off', $contact->id, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML" hx-disabled-elt="find button">
                                @csrf
                                @method('PATCH')
                                <input type="hidden" name="dialog" value="switch-off-{{ $contact->id }}">
                                {{-- :error="null": Several forms on the contact page send `reason`: a refused one's error shows at the top of the page (#215). --}}
                                <x-field name="reason" personal-note required maxlength="200" label="Reason" aria-label="Reason for switching off {{ $contact->name }}" full :error="null" :old="false" :returned="old('dialog') === 'switch-off-'.$contact->id" />
                                <x-form-actions>
                                    <x-button variant="secondary" size="sm">Switch off</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endunless
                @else
                    <form method="POST" action="{{ route('register.contacts.switch-on', $contact->id, false) }}" hx-patch="{{ route('register.contacts.switch-on', $contact->id, false) }}" hx-target="#login-{{ $contact->id }}" hx-swap="outerHTML" hx-disabled-elt="find button">
                        @csrf
                        @method('PATCH')
                        <x-button variant="secondary" size="sm">Switch on</x-button>
                    </form>
                @endif
            </div>
        @endif
    @else
        <x-empty size="base">No log-in.@if ($contact->email === null) A log-in is by email, so add an email first.@endif</x-empty>
        @if ($isAdmin && ! $isSelf)
            <div>
                <x-dialog id="give-login" title="Give {{ $contact->name }} a log-in" trigger="Give a log-in" button>
                    <form method="POST" action="{{ route('register.contacts.login.flag', $contact, false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="give-login">
                        <input type="hidden" name="login" value="user">
                        <x-fieldset legend="Access groups for the new log-in" :box="false" :stack="false" legend-class="mb-1" class="flex flex-wrap gap-x-4 gap-y-1">
                            @foreach ($accessGroupChoices as $accessGroup)
                                <x-checkbox name="groups[]" value="{{ $accessGroup->key }}" :checked="old('dialog') === 'give-login' && in_array($accessGroup->key, (array) old('groups', []), true)">{{ $accessGroup->name }}</x-checkbox>
                            @endforeach
                        </x-fieldset>
                        @if (old('dialog') === 'give-login')@error('groups')<p class="text-danger">{{ $message }}</p>@enderror @endif
                        @if ($confirmedElsewhere !== null)
                            <p>They last confirmed {{ $confirmedElsewhere }} as their log-in email, and their email is now {{ $contact->email }}. Giving the log-in at {{ $contact->email }} needs a reason: it goes in the audit trail, and {{ $confirmedElsewhere }} gets a notice with it. Only do this if they can no longer read {{ $confirmedElsewhere }}; otherwise put that address back first.</p>
                            <x-field name="reinstate_reason" personal-note maxlength="200" label="Reason for giving the log-in at the new address" aria-label="Reason for giving {{ $contact->name }}'s log-in at {{ $contact->email }}" full :error="null" :old="false" :returned="old('dialog') === 'give-login'" />
                        @endif
                        <x-form-actions>
                            <x-button size="sm">Give a log-in and send the invitation</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </div>
        @endif
    @endif
    @if (! empty($error))<p role="alert" tabindex="-1" class="text-danger">{{ $error }}</p>@endif
</div>
