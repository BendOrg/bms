{{-- Slot register.me.home: what the role of one of the person's homes means for work hours. --}}
@if ($help !== null)
    <span class="block rounded-lg bg-bend-teal-light px-2 py-1 text-sm text-bend-teal-dark">{{ $help }}</span>
@else
    <span class="block rounded-lg bg-bend-butter px-2 py-1 text-sm text-bend-ink">Work-hours roles are not set yet; ask whoever looks after the policies.</span>
@endif
