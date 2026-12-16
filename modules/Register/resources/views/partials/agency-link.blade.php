{{-- An agency's line ("Name (person), address"), linked to its contact page for those who may open it. Needs $agency. --}}
@can('see-person', $agency)<a href="{{ route('register.contacts.show', $agency->id, false) }}">{{ $agency->agencyLine() }}</a>@else{{ $agency->agencyLine() }}@endcan
