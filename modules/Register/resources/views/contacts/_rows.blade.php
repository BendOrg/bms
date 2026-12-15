{{-- The rows of the contacts list; the htmx search swaps these. --}}
@forelse ($contacts as $contact)
    <tr>
        <td>
            <a href="/contacts/{{ $contact->id }}" class="text-bend-teal underline">{{ $contact->list_name }}</a>@if (in_array($contact->id, $twoStepIds, true)) <x-two-step-lock label="Uses two-step log-in" class="align-baseline" />@endif
            @if ($contact->isOrganisation())<x-badge>Organisation</x-badge>@endif
        </td>
        <td>{{ $contact->email }}</td>
        <td>
            {{ $contact->login->label() }}
            @if ($contact->hasLogin() && ! $contact->active)<x-badge kind="warn">switched off</x-badge>@endif
        </td>
        <td>{{ $contact->accessGroups->pluck('name')->implode(', ') }}</td>
    </tr>
@empty
    <tr><td colspan="4" class="text-bend-soft">No contact matches.</td></tr>
@endforelse
