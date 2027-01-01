{{-- Opens Record time with $task picked (#470). --}}
<x-button variant="secondary" size="sm" class="max-sm:whitespace-normal" :href="route('wh.record', ['task' => $task->id], false)">Record hours<span class="sr-only"> on {{ $task->name }}</span></x-button>
