{{-- What officers asked about a person's entries as possible doubles, each with its three answers (#452). `questions`:
     the open ones, with the entry, its worker, its task and who asked loaded; `back`: this page. --}}
@props(['questions', 'back'])
@if ($questions->isNotEmpty())
    <x-card tone="orange" class="mb-4 max-w-3xl" id="questions">
        <x-card-title>{{ trans_choice('A question about these hours|Questions about these hours', $questions->count()) }}</x-card-title>
        <x-help class="mb-3">The hours count as recorded until you answer, and stay that way if you do nothing.</x-help>
        <ul class="flex flex-col gap-4">
            @foreach ($questions as $question)
                <li>
                    <p class="font-semibold">@hours($question->entry->hours) h on @dateLong($question->entry->work_date): {{ $question->entry->task->path() }}</p>
                    @if ($question->entry->noteBesideTask() !== null)<p class="text-sm text-muted">Note: {{ $question->entry->noteBesideTask() }}</p>@endif
                    <p class="my-2">{{ $question->askedBy->name }} asks: {{ $question->question }}</p>
                    <div class="flex flex-wrap items-center gap-2">
                        <x-dialog id="confirm-entry-{{ $question->entry_id }}" title="This entry is right" trigger="It’s right" button>
                            <form method="POST" action="{{ route('wh.entries.confirm', $question->entry_id, false) }}" class="flex flex-col gap-3">
                                @csrf
                                <input type="hidden" name="dialog" value="confirm-entry-{{ $question->entry_id }}">
                                <x-field name="answer" personal-note label="Anything to add (optional)" maxlength="200" full :returned="old('dialog') === 'confirm-entry-'.$question->entry_id" />
                                <x-form-actions>
                                    <x-button size="sm">It’s right</x-button>
                                    <x-button type="button" variant="secondary" size="sm" data-dialog-close>Cancel</x-button>
                                </x-form-actions>
                            </form>
                        </x-dialog>
                        @can('correct-wh-entry', $question->entry)
                            <x-workhours::correct-entry :entry="$question->entry" />
                        @endcan
                        @can('withdraw-entry', $question->entry)
                            <x-workhours::withdraw-entry :entry="$question->entry" :back="$back" />
                        @endcan
                    </div>
                </li>
            @endforeach
        </ul>
    </x-card>
@endif
