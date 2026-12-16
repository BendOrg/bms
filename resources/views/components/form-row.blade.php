{{-- Fields side by side, wrapping on a narrow screen, lined up on their bottom edge so a button beside them
     sits level with the controls (#218). `tight` puts them closer together. --}}
@props(['tight' => false])
<div {{ $attributes->class(['flex flex-wrap items-end', 'gap-2' => $tight, 'gap-3' => ! $tight]) }}>{{ $slot }}</div>
