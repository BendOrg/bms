@extends('layouts.app')
@section('title', 'Lot '.$lot->lot_no)
@section('content')
    @can('view-register')
        <x-breadcrumb :trail="[['Residents', route('register.overview', [], false)]]">Lot {{ $lot->lot_no }}</x-breadcrumb>
    @endcan
    <x-page-heading>Lot {{ $lot->lot_no }}</x-page-heading>

    @include('register::lots._body', ['level' => 2])
@endsection
