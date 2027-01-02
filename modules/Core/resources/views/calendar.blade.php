@extends('layouts.app')
@section('title', 'Calendar')
@section('content')
    <x-page-heading>Calendar</x-page-heading>
    @if ($url === null)
        <x-help>The calendar is not set up on this site yet.</x-help>
    @else
        <x-help class="mb-4 max-w-3xl">What is on at Bend. The calendar is kept on another website, not in BMS.</x-help>
        {{-- The sandbox lets the calendar work, but not lead the whole page away from BMS. --}}
        <iframe src="{{ $url }}" title="Bend calendar" class="h-[75vh] min-h-[500px] w-full rounded-lg border border-border bg-white"
            sandbox="allow-scripts allow-same-origin allow-forms allow-modals allow-downloads allow-popups allow-popups-to-escape-sandbox"></iframe>
    @endif
@endsection
