@extends('layouts.app')

@section('title', __('sanabel.errors.429_title'))
{{-- Thrown on addresses that carry a secret too (T-442): the card names the site. --}}
@section('share_url', url('/'))

@section('content')
    <x-errors.card
        icon="info"
        :title="__('sanabel.errors.429_title')"
        :body="__('sanabel.errors.429_body')" />
@endsection
