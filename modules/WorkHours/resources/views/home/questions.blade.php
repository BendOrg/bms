{{-- $asked: each person with open questions about their hours: the person, whether they are the viewer, and how many. --}}
@foreach ($asked as $line)
    <x-todo-line :href="route('wh.my-hours', $line['own'] ? [] : ['person' => $line['person']->id], false)">Answer {{ $line['count'] === 1 ? 'a question' : $line['count'].' questions' }} about {{ $line['own'] ? 'your' : $line['person']->name.'’s' }} hours.</x-todo-line>
@endforeach
