{{-- The rows of the contacts list; the htmx search swaps these. --}}
@forelse ($contacts as $contact)
    <tr>
        <td>
            <a href="/contacts/{{ $contact->id }}" class="text-bend-teal underline">{{ $contact->list_name }}</a>
            @if ($contact->isOrganisation())<x-badge>Organisation</x-badge>@endif
        </td>
        <td>{{ $contact->email }}</td>
        <td>
            {{ $contact->access_level->label() }}
            @if ($contact->hasLogin() && ! $contact->active)<x-badge kind="warn">switched off</x-badge>@endif
        </td>
    </tr>
@empty
    <tr><td colspan="3" class="text-bend-soft">No contact matches.</td></tr>
@endforelse
