{{-- Tick the focus groups and teams a person is in. $groups: current groups with parent loaded; $memberOf: ticked group ids;
     $readOnly: only list them, for an editor who may not set them. The committee is never a tick: one is on it by
     holding a seat, given on its page. --}}
@php $ticked = collect(old('groups', $memberOf))->map(fn ($id) => (int) $id)->all(); @endphp
<x-fieldset legend="Groups" :box="false" :gap="1" legend-class="font-semibold text-heading" class="text-sm">
    @if ($readOnly ?? false)
        <ul class="list-disc pl-5">
            @forelse ($groups->whereIn('id', $memberOf) as $group)
                <li>{{ $group->label() }}</li>
            @empty
                <li class="list-none text-muted">None.</li>
            @endforelse
        </ul>
        <span class="text-muted">Someone who manages every group's members changes these.</span>
    @else
        <div class="flex flex-wrap gap-x-6 gap-y-1">
            @forelse ($groups->reject(fn ($group) => $group->isCommittee()) as $group)
                <x-checkbox name="groups[]" value="{{ $group->id }}" :checked="in_array($group->id, $ticked, true)">{{ $group->label() }}</x-checkbox>
            @empty
                <span class="text-muted">No groups are set up yet.</span>
            @endforelse
        </div>
        <span class="text-muted">Unticking a group records that they left it. Ticking one they asked to join accepts their request.</span>
    @endif
</x-fieldset>
