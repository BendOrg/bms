{{-- One task. $row is 'task' (in its project's list) or 'review' (in "Not yet approved"); htmx swaps the row in place.
     The list passes $canManage, worked out once per group; TaskRowComposer works out $manage, $reopen, $own and $state. --}}
<tr id="{{ $row }}-{{ $task->id }}">
    @if ($row === 'review')
        <td>{{ $group->label() }} › {{ $task->project->name }}</td>
    @endif
    <td>
        <span class="font-semibold">{{ $task->name }}</span>
        @if ($task->scope)<span class="block text-muted">{{ $task->scope }}</span>@endif
    </td>
    <td>
        @if ($state === 'withdrawn')
            <x-badge kind="muted">Withdrawn</x-badge>
        @elseif ($state === 'declined')
            <x-badge kind="muted">Declined</x-badge>
            @if ($task->note)<span class="block text-muted">{{ $task->note }}</span>@endif
        @elseif ($state === 'closed')
            <x-badge kind="muted">Closed</x-badge>
        @elseif ($state === 'new')
            <x-badge kind="warn">New</x-badge>
        @else
            <x-badge kind="signed">Approved</x-badge>
        @endif
        @if ($row === 'review')
            <span class="block text-muted">Added by {{ $task->addedBy?->name ?? 'someone' }}, @date($task->created_at)</span>
        @endif
    </td>
    @if ($manage || $reopen || $row === 'review')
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
                        {{-- The reason is asked for in a pop-up, so the row stays three buttons (#383). The form inside still
                             swaps the row it sits in, which takes the pop-up with it. --}}
                        <x-dialog id="decline-{{ $row }}-{{ $task->id }}" title="Decline “{{ $task->name }}”" trigger="Decline" button>
                            <form method="POST" action="{{ route('wh.tasks.decline', $task->id, false) }}" class="flex flex-col gap-3" hx-post="{{ route('wh.tasks.decline', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                                @csrf
                                <input type="hidden" name="row" value="{{ $row }}">
                                <input type="hidden" name="dialog" value="decline-{{ $row }}-{{ $task->id }}">
                                {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                                <x-field name="note" personal-note required maxlength="255" label="Why it is declined" full :error="null" :old="false" />
                                <x-form-actions>
                                    <x-button size="sm">Decline the task</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                    {{-- Closing takes the task off every list, so a pop-up says so first (#452). --}}
                    <x-dialog id="close-{{ $row }}-{{ $task->id }}" title="Close “{{ $task->name }}”?" trigger="Close" button>
                        <form method="POST" action="{{ route('wh.tasks.close', $task->id, false) }}" class="flex flex-col gap-3" hx-post="{{ route('wh.tasks.close', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                            @csrf
                            <input type="hidden" name="row" value="{{ $row }}">
                            <input type="hidden" name="dialog" value="close-{{ $row }}-{{ $task->id }}">
                            <p>Close a task when the work is done. Nobody can record hours on it after that. The hours on it still count, and you can reopen it under “Closed tasks and projects”.</p>
                            <x-form-actions>
                                <x-button size="sm">Close the task</x-button>
                                <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                            </x-form-actions>
                        </form>
                    </x-dialog>
                </div>
                @if ($own && $task->approved_at === null)
                    <x-help class="mt-1">You added this task, so another member of the group approves it.</x-help>
                @endif
            @endif
            @if ($reopen)
                <form method="POST" action="{{ route('wh.tasks.reopen', $task->id, false) }}" hx-post="{{ route('wh.tasks.reopen', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                    @csrf
                    <input type="hidden" name="row" value="{{ $row }}">
                    <x-button variant="secondary" size="sm">Reopen</x-button>
                </form>
            @endif
            @if (! empty($error))<p role="alert" tabindex="-1" class="mt-1 text-sm text-danger">{{ $error }}</p>@endif
        </td>
    @endif
</tr>
