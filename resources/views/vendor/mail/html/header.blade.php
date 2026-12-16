{{-- The Bend header for every mail (#231): the small logo from the site and the name, linking to BMS. --}}
@props(['url'])
<tr>
<td class="header">
<a href="{{ $url }}" style="display: inline-block;">
<img src="{{ rtrim((string) config('app.url'), '/') }}/images/bend-logo-small.jpg" class="logo" alt="" width="40" height="40">{{ $slot }}
</a>
</td>
</tr>
