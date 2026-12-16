@extends('errors.layout')
@section('title', 'Too many tries')
@section('code', 'Error 429')
@section('heading', 'Too many tries')
@section('message')
    <p>There were too many tries in a short time. Wait a few minutes, then try again.</p>
@endsection
