@extends('errors.layout')
@section('title', 'Something went wrong')
@section('code', 'Error 500')
@section('heading', 'Something went wrong')
@section('message')
    <p>BMS could not finish this, and the change may not have been saved. Try again in a moment. If it happens again, tell whoever looks after BMS what you were doing.</p>
@endsection
