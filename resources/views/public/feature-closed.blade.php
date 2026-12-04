@extends('layouts.app')

@section('title', __('sanabel.features.closed_title'))

{{-- T-355 — a door the association closed.

     Not «غير موجود»: it exists, it was open, and it will open again. A reader
     who followed a link somebody forwarded months ago is told that plainly,
     and the same card every other refusal uses says it. --}}
@section('content')
    <x-errors.card
        icon="info"
        :title="__('sanabel.features.closed_title')"
        :body="__('sanabel.features.closed_body')" />
@endsection
