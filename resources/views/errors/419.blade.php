@extends('errors.layout')
@section('title', 'Page expired')
@section('code', 'Error 419')
@section('heading', 'The page was open too long')
@section('message')
    <p>For your safety, a form only works for a while after it is opened, and nothing was saved. Go back, reload the page, and fill it in again.</p>
@endsection
