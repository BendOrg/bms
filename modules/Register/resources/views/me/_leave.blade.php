{{-- The button that ends one's own stay today. Needs $stay. --}}
<form method="POST" action="{{ route('register.me.stays.leave', $stay->id, false) }}" class="mt-1">
    @csrf
    <x-button variant="secondary" size="sm">I've left</x-button>
</form>
