{{-- Slot register.me.home: what the role of one of the person's homes means for work hours. --}}
@if ($help !== null)
    <span class="block rounded-lg bg-info-surface px-2 py-1 text-sm text-info-ink">{{ $help }}</span>
@else
    <span class="block rounded-lg bg-notice px-2 py-1 text-sm text-body">Work-hours roles are not set yet; ask whoever looks after the policies.</span>
@endif
