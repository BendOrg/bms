{{-- One task. $row is 'task' (in its project's list) or 'review' (in "Not yet approved"); htmx swaps the row in place.
     The list passes $canManage, worked out once per group; the htmx single-row response asks the gate. --}}
@php
    $group = $task->project->group;
    $manage = ($canManage ?? auth()->user()->can('manage-group-tasks', $group)) && $task->status === \Modules\WorkHours\Tasks\TaskStatus::Listed && $task->withdrawn_at === null;
    $own = $task->added_by === auth()->id();
@endphp
<tr id="{{ $row }}-{{ $task->id }}">
    @if ($row === 'review')
        <td>{{ $group->label() }} › {{ $task->project->name }}</td>
    @endif
    <td>
        <span class="font-semibold">{{ $task->name }}</span>
        @if ($task->scope)<span class="block text-bend-soft">{{ $task->scope }}</span>@endif
    </td>
    <td>
        @if ($task->withdrawn_at !== null)
            <x-badge kind="muted">Withdrawn</x-badge>
        @elseif ($task->status === \Modules\WorkHours\Tasks\TaskStatus::Declined)
            <x-badge kind="muted">Declined</x-badge>
            @if ($task->note)<span class="block text-bend-soft">{{ $task->note }}</span>@endif
        @elseif ($task->status === \Modules\WorkHours\Tasks\TaskStatus::Closed)
            <x-badge kind="muted">Closed</x-badge>
        @elseif ($task->approved_at === null)
            <x-badge kind="warn">New</x-badge>
        @else
            <x-badge kind="signed">Approved</x-badge>
        @endif
        @if ($row === 'review')
            <span class="block text-bend-soft">Added by {{ $task->addedBy?->name ?? 'someone' }}, @date($task->created_at)</span>
        @endif
    </td>
    @if ($manage || $row === 'review')
        <td>
            @if ($manage)
                <div class="flex flex-wrap items-start gap-2">
                    @if ($task->approved_at === null && ! $own)
                        <form method="POST" action="{{ route('wh.tasks.approve', $task->id, false) }}" hx-post="{{ route('wh.tasks.approve', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                            @csrf
                            <input type="hidden" name="row" value="{{ $row }}">
                            <x-button size="sm">Approve</x-button>
                        </form>
                    @endif
                    @if (! $own)
                        <form method="POST" action="{{ route('wh.tasks.decline', $task->id, false) }}" class="flex items-end gap-1" hx-post="{{ route('wh.tasks.decline', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                            @csrf
                            <input type="hidden" name="row" value="{{ $row }}">
                            <x-field name="note" personal-note required maxlength="255" label="Why it is declined" aria-label="Why it is declined: {{ $task->name }}" :error="null" :old="false" />
                            <x-button variant="secondary" size="sm">Decline</x-button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('wh.tasks.close', $task->id, false) }}" hx-post="{{ route('wh.tasks.close', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                        @csrf
                        <input type="hidden" name="row" value="{{ $row }}">
                        <x-button variant="secondary" size="sm">Close</x-button>
                    </form>
                </div>
                @if ($own && $task->approved_at === null)
                    <p class="mt-1 text-sm text-bend-soft">You added this task, so another convenor approves it.</p>
                @endif
            @endif
            @if (! empty($error))<p role="alert" tabindex="-1" class="mt-1 text-sm text-red-700">{{ $error }}</p>@endif
        </td>
    @endif
</tr>
