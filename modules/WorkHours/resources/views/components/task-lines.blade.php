{{-- A task wherever hours are listed (#466): its group, team and project on the first line, small; the task, and the
     entry's note after it, on the second. `href` links the task. `place` replaces the first line where the page
     already says part of it (Tasks this period names the group in its heading). --}}
@props(['task', 'note' => null, 'href' => null, 'place' => null])
<span class="block text-xs text-muted">{{ $place ?? $task->place() }}</span>
<span class="block min-w-48">
    @if ($href !== null)
        <a href="{{ $href }}">{{ $task->name }}</a>
    @else
        <span class="font-semibold">{{ $task->name }}</span>
    @endif
    @if (filled($note))
        <span>· {{ $note }}</span>
    @endif
</span>
