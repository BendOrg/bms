{{-- The print button (#230): resources/ts/print.ts prints the page, opening every fold first. Never printed itself.
     It is the outline button (#218). --}}
<x-button type="button" variant="outline" size="sm" data-print :attributes="$attributes->class(['pointer-coarse:min-h-11 print:hidden'])">{{ $slot->isEmpty() ? 'Print' : $slot }}</x-button>
