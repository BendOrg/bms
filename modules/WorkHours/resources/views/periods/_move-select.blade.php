{{-- The task list of an entry's Move pop-up, loaded on demand (EntryMoveFormController). --}}
<x-field type="select" name="task_id" label="Move to" required full data-picker="Group|Team|Task" :returned="false">
    <option value="">Pick a task</option>
    @foreach ($targets as $target)
        <optgroup label="{{ $target['label'] }}">
            @foreach ($target['tasks'] as $option)
                @if ($option['id'] !== $entry->task_id)
                    <option value="{{ $option['id'] }}" data-steps="{{ $option['steps'] }}" @selected($option['id'] === $chosen)>{{ $option['text'] }}</option>
                @endif
            @endforeach
        </optgroup>
    @endforeach
</x-field>
