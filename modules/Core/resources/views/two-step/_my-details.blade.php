{{-- The person's own two-step log-in; TwoStepComposer adds $twoStep. --}}
<x-section-heading tone="teal">Two-step log-in</x-section-heading>
<x-card tone="teal">
    <div class="flex flex-col gap-3 text-sm">
        @if ($twoStep === null)
            <p>Two-step log-in asks for a code from an app on your phone as well as your password. It keeps your log-in safe if your password leaks.</p>
            <p>Setting it up takes a few minutes, and you get recovery codes in case you lose your phone.</p>
            <div><x-button :href="route('core.me.two-step', [], false)">Set up two-step log-in</x-button></div>
        @else
            <p>On since @localDateLong($twoStep->confirmed_at)</p>
            <p>{{ $twoStep->codesLeft() }} recovery codes left</p>
            <p>If you lose your phone, ask a system admin to reset it.</p>
            <div>
                <x-dialog id="renew-recovery-codes" title="Make new recovery codes" trigger="Make new recovery codes" button>
                    <form method="POST" action="{{ route('core.me.two-step.renew', [], false) }}" class="flex flex-col gap-3">
                        @csrf
                        <input type="hidden" name="dialog" value="renew-recovery-codes">
                        <x-field label="Code from your app, to make new recovery codes" name="code" required inputmode="numeric" autocomplete="one-time-code" maxlength="20" full :old="false" :returned="old('dialog') === 'renew-recovery-codes'" />
                        <x-form-actions>
                            <x-button size="sm">Make new recovery codes</x-button>
                            <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                        </x-form-actions>
                    </form>
                </x-dialog>
            </div>
        @endif
    </div>
</x-card>
