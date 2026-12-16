{{-- The print button (#230): resources/ts/print.ts prints the page, opening every fold first. Never printed itself. --}}
<button type="button" data-print {{ $attributes->class(['cursor-pointer rounded-lg border border-bend-teal px-2.5 py-1 text-bend-teal-dark hover:bg-white pointer-coarse:min-h-11 print:hidden']) }}>{{ $slot->isEmpty() ? 'Print' : $slot }}</button>
