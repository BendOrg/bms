{{-- Tick the focus groups, teams and committees. $groups: current groups with parent loaded; $memberOf: ticked group ids. --}}
@php $ticked = collect(old('groups', $memberOf))->map(fn ($id) => (int) $id)->all(); @endphp
<x-fieldset legend="Groups" :box="false" :gap="1" legend-class="font-semibold text-heading" class="text-sm">
    <div class="flex flex-wrap gap-x-6 gap-y-1">
        @forelse ($groups as $group)
            <x-checkbox name="groups[]" value="{{ $group->id }}" :checked="in_array($group->id, $ticked, true)">{{ $group->label() }}</x-checkbox>
        @empty
            <span class="text-muted">No groups are set up yet.</span>
        @endforelse
    </div>
    <span class="text-muted">Unticking a group records that they left it.</span>
</x-fieldset>
