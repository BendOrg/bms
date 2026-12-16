@extends('layouts.app')
@section('title', $group->label())
@section('content')
    <p class="text-sm text-bend-soft"><a href="{{ route('register.groups.index', [], false) }}">Community groups</a> › {{ $group->label() }}</p>
    <x-page-heading>{{ $group->label() }}</x-page-heading>
    <p class="mb-4 text-sm text-bend-soft">{{ \Modules\Register\Models\Group::KINDS[$group->kind] ?? $group->kind }}</p>

    @if (session('status'))
        <x-flash>{{ session('status') }}</x-flash>
    @endif
    @if ($errors->any())
        <x-flash warn>
            <ul class="list-disc pl-5">@foreach ($errors->all() as $message)<li>{{ $message }}</li>@endforeach</ul>
        </x-flash>
    @endif

    <x-card class="mb-6 max-w-3xl">
        <x-section-heading>Members and convenors</x-section-heading>
        @if ($memberships->isEmpty())
            <p class="mb-3 text-sm text-bend-soft">Nobody belongs to this group yet. People tick their groups on their own details.</p>
        @else
            <x-table class="mb-3">
                <thead><tr><th>Name</th><th>Role</th><th></th></tr></thead>
                <tbody>
                    @foreach ($memberships as $membership)
                        <tr>
                            <td>{{ $membership->contact->name }}</td>
                            <td>@if ($membership->group_role === 'convenor')<x-badge kind="signed">convenor</x-badge>@else member @endif</td>
                            <td>
                                @if ($membership->group_role === 'convenor')
                                    <form method="POST" action="{{ route('register.groups.convenors.stand-down', ['communityGroup' => $group->id, 'contact' => $membership->contact_id], false) }}">
                                        @csrf
                                        <x-button size="sm" variant="secondary">No longer convenor</x-button>
                                    </form>
                                @else
                                    <form method="POST" action="{{ route('register.groups.convenors.store', $group->id, false) }}">
                                        @csrf
                                        <input type="hidden" name="contact_id" value="{{ $membership->contact_id }}">
                                        <x-button size="sm" variant="secondary">Make convenor</x-button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </x-table>
        @endif
        <form method="POST" action="{{ route('register.groups.convenors.store', $group->id, false) }}" class="flex flex-wrap items-end gap-2">
            @csrf
            <x-field type="select" label="Name someone else as convenor" name="contact_id" required :error="null">
                <option value="">Choose a person</option>
                @foreach ($people as $person)
                    <option value="{{ $person->id }}">{{ $person->name }}</option>
                @endforeach
            </x-field>
            <x-button size="sm">Name as convenor</x-button>
        </form>
    </x-card>

    <x-card tone="teal" class="mb-6 max-w-2xl">
        <x-section-heading>Rename</x-section-heading>
        <form method="POST" action="{{ route('register.groups.rename', $group->id, false) }}" class="flex flex-wrap items-end gap-2">
            @csrf
            @method('PATCH')
            <x-field label="Name" name="name" required maxlength="150" :value="$group->name" :error="null" />
            <x-button size="sm">Save the name</x-button>
        </form>
    </x-card>

    <x-card class="max-w-2xl">
        <x-section-heading>Withdraw</x-section-heading>
        @if ($children->isNotEmpty())
            <p class="text-sm text-bend-soft">Groups within this one are still current ({{ $children->pluck('name')->join(', ') }}). Withdraw them first.</p>
        @else
            <p class="mb-2 text-sm text-bend-soft">For a group added by mistake, or one that has stopped. Its members and convenors are withdrawn with it; nothing is deleted.</p>
            @include('register::partials.withdraw', ['action' => route('register.groups.withdraw', $group->id, false), 'what' => $group->name])
        @endif
    </x-card>
@endsection
