<x-card tone="teal"><form method="POST" action="/logins/invite" class="space-y-3">
    @csrf
    <h3 class="font-semibold text-bend-teal-dark">Invite people</h3>
    <p class="text-sm text-bend-soft">One person per line: <code>Name, email, level</code>. Levels: {{ collect($levels)->map->label()->implode(', ') }}. Everyone is checked first; if any line is wrong, nobody is invited.</p>
    <x-input type="textarea" name="batch" rows="6" required full class="font-mono">{{ old('batch') }}</x-input>
    @error('batch')
        <ul class="list-disc pl-5 text-sm text-red-700">
            @foreach ($errors->get('batch') as $message)<li>{{ $message }}</li>@endforeach
        </ul>
    @enderror
    <x-button>Send invitations</x-button>
</form></x-card>
