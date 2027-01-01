{{-- The viewer's own jobs, at the top of the Job board (#473): those taken, then the done ones in a fold, so they never push
     the open jobs down. Needs $taken, $done and what _my-job needs. --}}
<section id="my-jobs" class="mb-6">
    <x-section-heading tone="teal">My jobs</x-section-heading>
    @forelse ($taken as $job)
        @include('workhours::board._my-job')
    @empty
        <x-empty>You have no job to do. Take one from the open jobs below.</x-empty>
    @endforelse
    @if ($done->total() > 0)
        <x-fold-card id="my-done-jobs" class="mt-3 max-w-3xl">
            <x-slot:summary><span class="font-semibold">Jobs you've done</span> <x-help as="span">{{ trans_choice(':count job|:count jobs', $done->total()) }}</x-help></x-slot:summary>
            @foreach ($done as $job)
                @include('workhours::board._my-job')
            @endforeach
            {{ $done->links() }}
        </x-fold-card>
    @endif
</section>
