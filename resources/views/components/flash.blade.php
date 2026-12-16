{{-- A message box (#217). It is a <div>, so it can hold a list or a form. Kinds:
     `status` (default): butter with amber edge, role="status", read out politely ("Saved").
     `warn` (or the `warn` attribute): peach with orange edge, no role, for a standing notice on the page.
     `error`: peach with red edge, role="alert", for what stopped a save.
     Pass `role` to choose another role, or role="" for none. --}}
@props(['kind' => null, 'warn' => false])
@php
    $kind ??= $warn ? 'warn' : 'status';
    [$styles, $role] = [
        'status' => ['border-bend-amber bg-bend-butter', 'status'],
        'warn' => ['border-bend-orange-bright bg-bend-peach', null],
        'error' => ['border-red-700 bg-bend-peach', 'alert'],
    ][$kind] ?? throw new InvalidArgumentException("Unknown flash kind '{$kind}'");
    $role = $attributes->has('role') ? ($attributes->get('role') ?: null) : $role;
@endphp
<div {{ $attributes->except('role')->class(['mb-4 rounded-lg border-l-4 px-3.5 py-2.5 text-sm text-bend-ink', $styles])->merge(array_filter(['role' => $role])) }}>{{ $slot }}</div>
