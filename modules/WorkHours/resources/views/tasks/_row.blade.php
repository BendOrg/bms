{{-- One task in its project's list; htmx swaps the row in place. The list passes $canClose, worked out once per group, and $ownTaskIds, once per page;
     TaskRowComposer works out $own, $record, $close, $reopen, $decline and $state. --}}
<tr id="task-{{ $task->id }}">
    <td>
        <span class="flex gap-1.5">@if ($own)<x-icon name="star" class="mt-0.5 size-4 flex-none text-primary-edge" /><span class="sr-only">You have worked on this: </span>@endif<span class="font-semibold">{{ $task->name }}</span></span>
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
        @else
            <x-badge kind="signed">Open</x-badge>
        @endif
    </td>
    @if ($record || $close || $reopen || $decline)
        <td>
            @if ($record || $close || $decline)
                <div class="flex flex-wrap items-start gap-2">
                    @if ($record)
                        @include('workhours::tasks._record-button')
                    @endif
                    @if ($decline)
                        {{-- The reason is asked for in a pop-up, so the row stays two buttons (#383). The form inside still
                             swaps the row it sits in, which takes the pop-up with it. --}}
                        <x-dialog id="decline-task-{{ $task->id }}" title="Decline “{{ $task->name }}”" trigger="Decline" button>
                            <form method="POST" action="{{ route('wh.tasks.decline', $task->id, false) }}" class="flex flex-col gap-3" hx-post="{{ route('wh.tasks.decline', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                                @csrf
                                <input type="hidden" name="dialog" value="decline-task-{{ $task->id }}">
                                {{-- :error="null": Several forms on this page send this field, one for each row: a refused one's error shows at the top of the page, not in every row (#215). --}}
                                <x-field name="note" personal-note required maxlength="255" label="Why it is declined" full :error="null" :old="false" />
                                <x-help>The hours on a declined task no longer count, and the people who worked them get an email.</x-help>
                                <x-form-actions>
                                    <x-button size="sm">Decline the task</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                    @if ($close)
                        {{-- Closing takes the task off every list, so a pop-up says so first (#452). --}}
                        <x-dialog id="close-task-{{ $task->id }}" title="Close “{{ $task->name }}”?" trigger="Close" button>
                            <form method="POST" action="{{ route('wh.tasks.close', $task->id, false) }}" class="flex flex-col gap-3" hx-post="{{ route('wh.tasks.close', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                                @csrf
                                <input type="hidden" name="dialog" value="close-task-{{ $task->id }}">
                                <p>Close a task when the work is done. Nobody can record hours on it after that. The hours on it still count, and you can reopen it under “Closed tasks and projects”.</p>
                                <x-form-actions>
                                    <x-button size="sm">Close the task</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                    @endif
                </div>
            @endif
            @if ($reopen)
                <form method="POST" action="{{ route('wh.tasks.reopen', $task->id, false) }}" hx-post="{{ route('wh.tasks.reopen', $task->id, false) }}" hx-target="closest tr" hx-swap="outerHTML" hx-disabled-elt="find button">
                    @csrf
                    <x-button variant="secondary" size="sm">Reopen</x-button>
                </form>
            @endif
            @if (! empty($error))<p role="alert" tabindex="-1" class="mt-1 text-sm text-danger">{{ $error }}</p>@endif
        </td>
    @endif
</tr>
