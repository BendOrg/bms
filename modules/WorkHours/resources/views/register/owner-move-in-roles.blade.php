{{-- Slot register.owner-move-in.roles: the (i) help for each role an owner may move someone in as. --}}
<ul class="-mt-2 flex flex-col gap-1">
    @foreach ($roleHelp as $role => $text)
        <x-help as="li">(i) {{ $roleNames[$role] }}: {{ $text }}</x-help>
    @endforeach
</ul>
