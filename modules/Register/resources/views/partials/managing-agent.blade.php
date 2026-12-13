{{-- The managing agent field, for the tenant role only. Needs $show; $oob swaps it in with the role help. --}}
<div id="managing-agent" @if (! empty($oob)) hx-swap-oob="true" @endif>
    @if ($show)
        <x-input label="Managing agent (optional)" name="managing_agent" maxlength="500" :value="$value ?? old('managing_agent')" full />
    @endif
</div>
