<form method="POST" action="/logins/invite" class="space-y-3 rounded border border-slate-200 bg-white p-4">
    @csrf
    <h3 class="font-medium">Invite people</h3>
    <p class="text-sm text-slate-600">One person per line: <code>Name, email, level</code>. Levels: {{ collect($levels)->map->label()->implode(', ') }}. Everyone is checked first; if any line is wrong, nobody is invited.</p>
    <textarea name="batch" rows="6" required class="w-full rounded border border-slate-300 px-3 py-2 font-mono text-sm">{{ old('batch') }}</textarea>
    @error('batch')
        <ul class="list-disc pl-5 text-sm text-red-700">
            @foreach ($errors->get('batch') as $message)<li>{{ $message }}</li>@endforeach
        </ul>
    @enderror
    <button type="submit" class="rounded bg-slate-900 px-3 py-2 font-medium text-white">Send invitations</button>
</form>
