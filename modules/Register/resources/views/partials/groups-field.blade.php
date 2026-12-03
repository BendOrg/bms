{{-- Tick the focus groups, teams and committees. $groups: current groups with parent loaded; $memberOf: ticked group ids. --}}
@php $ticked = collect(old('groups', $memberOf))->map(fn ($id) => (int) $id)->all(); @endphp
<fieldset class="flex flex-col gap-1 text-sm">
    <legend class="font-semibold text-bend-teal-dark">Groups</legend>
    <div class="flex flex-wrap gap-x-6 gap-y-1">
        @forelse ($groups as $group)
            <label class="flex items-center gap-2"><input type="checkbox" name="groups[]" value="{{ $group->id }}" @checked(in_array($group->id, $ticked, true))> {{ $group->label() }}</label>
        @empty
            <span class="text-bend-soft">No groups are set up yet.</span>
        @endforelse
    </div>
    <span class="text-bend-soft">Unticking a group records that they left it.</span>
</fieldset>
