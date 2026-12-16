@php $twoStep = \Modules\Core\Models\TwoStepLogin::currentFor(auth()->user()); @endphp
<x-section-heading tone="teal">Two-step log-in</x-section-heading>
<x-card tone="teal">
    <div class="flex flex-col gap-3 text-sm">
        @if ($twoStep === null)
            <p>Two-step log-in asks for a code from an app on your phone as well as your password. It keeps your log-in safe if your password leaks.</p>
            <p>Setting it up takes a few minutes, and you get recovery codes in case you lose your phone.</p>
            <div><a href="{{ route('core.me.two-step', [], false) }}" class="inline-flex rounded-lg border border-transparent bg-bend-orange px-3 py-1.5 text-sm font-semibold text-white hover:bg-bend-orange-dark no-underline">Set up two-step log-in</a></div>
        @else
            <p>On since @dateLong($twoStep->confirmed_at->timezone('Australia/Sydney'))</p>
            <p>{{ $twoStep->codesLeft() }} recovery codes left</p>
            <p>If you lose your phone, ask a system admin to reset it.</p>
            <form method="POST" action="{{ route('core.me.two-step.codes', [], false) }}" class="flex flex-wrap items-end gap-2">
                @csrf
                <x-field label="Code from your app, to make new recovery codes" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="20" :old="false" />
                <x-button variant="secondary" size="sm">Make new recovery codes</x-button>
            </form>
        @endif
    </div>
</x-card>
