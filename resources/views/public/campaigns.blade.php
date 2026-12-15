@extends('layouts.app')
@section('title', __('sanabel.public.campaigns'))

@section('content')
    <h1 class="mb-6 text-2xl">{{ __('sanabel.public.campaigns') }}</h1>

    {{--
        T-483 — «ضروري نحتاج امكانية البحث برقم الملف في الحالات و الكفالات،
        و الفزعات», 15 December. A plain form, so the search is in the
        address (`?file=`) and a link to it can be sent on.
    --}}
    <form method="GET" action="{{ route('campaigns.public') }}" class="mb-6" role="search">
        <label for="file-search" class="sr-only">{{ __('sanabel.public.file_search') }}</label>
        <div class="flex items-center gap-2 sm:max-w-md">
            <input
                id="file-search"
                type="search"
                name="file"
                value="{{ $file }}"
                placeholder="{{ __('sanabel.public.file_search') }}"
                autocomplete="off"
                dir="auto"
                maxlength="40"
                class="field min-w-0 flex-1"
            >
            <button type="submit" class="btn-primary shrink-0">{{ __('sanabel.public.file_search_submit') }}</button>
            @if ($searching)
                <a href="{{ route('campaigns.public') }}" class="btn-secondary shrink-0 no-underline">
                    {{ __('sanabel.public.file_search_clear') }}
                </a>
            @endif
        </div>
    </form>

    @if ($campaigns->isEmpty())
        {{-- One answer for a number nobody holds and a file this page does not show. --}}
        <x-empty-state :title="$searching ? __('sanabel.public.file_search_none') : __('sanabel.public.no_campaigns')" />
    @else
        <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
            @foreach ($campaigns as $campaign)
                <x-campaign-card :campaign="$campaign" :monthly="$monthlyFunding[$campaign->id] ?? null" />
            @endforeach
        </div>

        <div class="mt-8">{{ $campaigns->links() }}</div>
    @endif
@endsection
