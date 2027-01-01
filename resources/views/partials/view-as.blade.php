{{-- For system admins only (#469): "View as" in the header, which chooses the access group to view BMS as.
     Needs $viewAsGroups and $viewingAs. --}}
<x-dialog id="view-as" title="View BMS as an access group" trigger="View as" button>
    <form method="POST" action="{{ route('core.me.view-as', [], false) }}" class="flex flex-col gap-3">
        @csrf
        <input type="hidden" name="dialog" value="view-as">
        <x-help>You see and can do only what this group allows, until you switch back.</x-help>
        <x-field name="access_group" type="select" label="Access group" required full :returned="old('dialog') === 'view-as'">
            @foreach ($viewAsGroups as $key => $name)
                <option value="{{ $key }}" @selected($name === $viewingAs)>{{ $name }}</option>
            @endforeach
        </x-field>
        <x-form-actions>
            <x-button size="sm">View as this group</x-button>
            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
        </x-form-actions>
    </form>
</x-dialog>
