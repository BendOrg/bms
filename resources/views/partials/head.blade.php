{{-- The <head> every layout shares (#216). `csrf`: false leaves the token out (the error pages,
     which may be drawn without a session). Pages add their own head tags with @push('head'). --}}
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
@if ($csrf ?? true)
<meta name="csrf-token" content="{{ csrf_token() }}">
@endif
<meta name="theme-color" content="#B4530A">
{{-- The page's title (already escaped by @section) and the site name. --}}
<title>{!! $__env->hasSection('title') ? $__env->yieldContent('title').' · Bend BMS' : 'Bend BMS' !!}</title>
<link rel="icon" href="/images/bend-logo-small.jpg" type="image/jpeg">
@vite(['resources/css/app.css', 'resources/ts/app.ts'])
@stack('head')
