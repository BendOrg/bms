{{-- Under an agency shown on the lot page: "Edit details" for an officer always, and for an owner when no
     other lot uses the agency; other owners see why not. Needs $agency and $id (the edit dialog's id). --}}
@if ($changesAgents)
    <br>
    @if (! $ownerControls)
        @include('register::partials.agency-edit-dialog', ['id' => $id, 'action' => "/register/agencies/{$agency->id}", 'agency' => $agency, 'lot' => $lot->id])
    @elseif ($ownerMayEdit[$agency->id] ?? false)
        @include('register::partials.agency-edit-dialog', ['id' => $id, 'action' => "/my-lots/{$lot->id}/agencies/{$agency->id}", 'agency' => $agency])
    @else
        <span class="text-sm text-bend-soft">{{ \Modules\Register\Http\Controllers\AgencyController::OTHER_LOTS }}</span>
    @endif
@endif
