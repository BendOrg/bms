{{-- "Add a project", a button with its pop-up, for a page that lists several groups: Task lists and Record time (#460).
     $projectGroups: the groups whose tasks the user manages, every group they are in among them; $back: the page to come back to, or null for Task lists. --}}
<x-dialog id="add-project" title="Add a project" trigger="Add a project" button>
    <form method="POST" action="{{ route('wh.projects.store', [], false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="add-project">
        @if (($back ?? null) !== null)<input type="hidden" name="back" value="{{ $back }}">@endif
        <x-field type="select" name="group_id" label="Group" required full :returned="old('dialog') === 'add-project'">
            @foreach ($projectGroups as $group)
                <option value="{{ $group->id }}" @selected(old('dialog') === 'add-project' && (string) old('group_id') === (string) $group->id)>{{ $group->label() }}</option>
            @endforeach
        </x-field>
        <x-field name="name" label="New project" required maxlength="120" full :returned="old('dialog') === 'add-project'" />
        <x-form-actions>
            <x-button size="sm">Add the project</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
