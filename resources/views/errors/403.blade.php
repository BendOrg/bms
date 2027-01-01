@extends('errors.layout')
@section('title', 'Not allowed')
@section('code', 'Error 403')
@section('heading', 'You may not open this page')
@section('message')
    {{-- BMS's own refusals (abort(403, '...')) are written for the reader; the framework's generic one is not shown. --}}
    @if ($exception->getMessage() !== '' && $exception->getMessage() !== 'This action is unauthorized.')
        <p>{{ $exception->getMessage() }}</p>
    @endif
    @if (($viewingAs ?? null) !== null)
        <p>You're viewing BMS as <strong>{{ $viewingAs }}</strong>, and that group cannot open this page.</p>
        @include('partials.view-as-stop')
    @else
        <p>Your log-in does not give you this page. If you think it should, ask whoever looks after the access groups.</p>
    @endif
@endsection
