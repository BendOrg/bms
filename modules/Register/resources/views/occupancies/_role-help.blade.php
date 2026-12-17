{{-- The help beside the role on the move-in form: what the modules add to the page slot register.move-in.role for
     the role and the moving-in day, or why a move-in that day cannot go ahead. The form swaps it on a change (#130). --}}
<div id="role-help">
    @if ($problem !== null)
        <span class="text-sm text-danger">{{ $problem }}</span>
    @else
        @pageSlot('register.move-in.role', ['role' => $role, 'movedIn' => $movedInDay])
    @endif
</div>
