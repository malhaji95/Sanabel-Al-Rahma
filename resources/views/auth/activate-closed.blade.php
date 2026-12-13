{{--
    T-442 — one page for every link that cannot be used, whatever the reason,
    so the address tells nobody whether a file stands behind it.
--}}
@extends('layouts.app')
@section('title', __('sanabel.family_activation.closed_title'))

@section('content')
    <div class="mx-auto max-w-md">
        <div class="card space-y-3">
            <h1 class="text-xl">{{ __('sanabel.family_activation.closed_title') }}</h1>
            <p class="text-sm" style="color: var(--text-muted);">{{ __('sanabel.family_activation.closed') }}</p>
        </div>
    </div>
@endsection
