{{-- The way back from viewing BMS as an access group (#469). --}}
<form method="POST" action="{{ route('core.me.view-as.stop', [], false) }}">
    @csrf
    <x-button size="sm">Back to system admin</x-button>
</form>
