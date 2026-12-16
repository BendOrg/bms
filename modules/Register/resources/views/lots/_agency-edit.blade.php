{{-- Under an agency shown on the lot page: "Edit details" for an officer always, and for an owner when no
     other lot uses the agency; other owners see why not. Nothing for an agency off the list (withdrawn or
     awaiting removal). Needs $agency and $id (the edit dialog's id). --}}
@if ($changesAgents && $agencies->contains('id', $agency->id))
    @if (! $ownerControls)
        @include('register::partials.agency-edit-dialog', ['id' => $id, 'action' => route('register.agencies.update', $agency->id, false), 'agency' => $agency, 'lot' => $lot->id])
    @elseif ($ownerMayEdit[$agency->id] ?? false)
        @include('register::partials.agency-edit-dialog', ['id' => $id, 'action' => route('register.my-lots.agencies.update', ['lot' => $lot->id, 'contact' => $agency->id], false), 'agency' => $agency])
    @else
        <span class="text-sm text-bend-soft">{{ \Modules\Register\Http\Controllers\AgencyController::OTHER_LOTS }}</span>
    @endif
@endif
