@extends('layouts.app')

@section('title', __('sanabel.shamcash.returned_title'))

{{-- T-386 — الصفحة التي يعود إليها المتبرع من شام كاش.

     ولا تدّعي شيئًا عن الدفع. المتبرع يصل إلى هنا سواء دفع أو أغلق الصفحة,
     وما يقرّر ذلك هو الإشعار الآتي من شام كاش لا عودة المتصفّح. فأن نقول
     «تمّ تبرعك» هنا وعد لا نملكه. --}}
@section('content')
    <div class="mx-auto max-w-lg px-4 py-10 text-center">
        <h1 class="text-xl font-semibold">{{ __('sanabel.shamcash.returned_title') }}</h1>

        <p class="mt-3 text-sm" style="color: var(--text-muted);">
            {{ __('sanabel.shamcash.returned_body') }}
        </p>

        <div class="mt-6 space-y-2">
            @auth
                <a href="{{ route('donor.portal') }}" class="btn-primary w-full justify-center">
                    {{ __('sanabel.shamcash.returned_portal') }}
                </a>
            @endauth

            <a href="{{ url('/') }}" class="btn-secondary w-full justify-center">
                {{ __('sanabel.shamcash.returned_home') }}
            </a>
        </div>
    </div>
@endsection
