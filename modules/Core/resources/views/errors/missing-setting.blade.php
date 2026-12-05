@extends('layouts.app')
@php($heading ??= 'A policy setting is missing')
@section('title', $heading)
@section('content')
    <x-page-heading>{{ $heading }}</x-page-heading>
    <p class="mt-4">{{ $message }}</p>
    <p class="mt-2 text-sm text-bend-soft">Nothing has been guessed. The Treasurer can add the line under <a href="/settings" class="underline">Policy settings</a>, and then this page will work.</p>
@endsection
