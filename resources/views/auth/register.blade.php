{{--
    T-337 — «احتاج ان يتم اتاحة انشاء حساب للمتبرع من الواجهة … حاليا يوجد
    فقط خيار تسجيل الدخول بدون تسجيل حساب جديد», 2 December.

    The telephone is required and the help text says why: it is what joins
    this account to the giving already done under it, by the same key T-108
    gave a returning guest.
--}}
@extends('layouts.app')
@section('title', __('sanabel.auth.register_title'))

@section('content')
    <div class="mx-auto max-w-md">
        <div class="mb-6 flex justify-center">
            <x-brand.logo-plate variant="full" :height="140" />
        </div>

        <form method="POST" action="{{ route('register') }}" class="card space-y-5">
            @csrf

            <div>
                <h1 class="text-xl">{{ __('sanabel.auth.register_title') }}</h1>
                <p class="mt-1 text-sm" style="color: var(--text-muted);">
                    {{ __('sanabel.auth.register_lead') }}
                </p>
            </div>

            <x-form-errors />

            <div>
                <label class="field-label" for="name">{{ __('sanabel.user.name') }}</label>
                <input id="name" type="text" name="name" value="{{ old('name') }}"
                       class="field" required autofocus autocomplete="name">
            </div>

            <div>
                <label class="field-label" for="email">{{ __('sanabel.user.email') }}</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}"
                       class="field" dir="ltr" required autocomplete="email">
            </div>

            <div>
                <label class="field-label" for="phone">{{ __('sanabel.auth.phone') }}</label>
                <input id="phone" type="tel" name="phone" value="{{ old('phone') }}"
                       class="field" dir="ltr" inputmode="numeric"
                       required autocomplete="tel">
                <p class="mt-1 text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.auth.phone_help') }}
                </p>
            </div>

            <div>
                <label class="field-label" for="password">{{ __('sanabel.user.password') }}</label>
                <input id="password" type="password" name="password" class="field"
                       required autocomplete="new-password">
                <p class="mt-1 text-xs" style="color: var(--text-muted);">
                    {{ __('sanabel.auth.password_help') }}
                </p>
            </div>

            <div>
                <label class="field-label" for="password_confirmation">
                    {{ __('sanabel.auth.password_confirm') }}
                </label>
                <input id="password_confirmation" type="password" name="password_confirmation"
                       class="field" required autocomplete="new-password">
            </div>

            <button type="submit" class="btn-primary w-full">{{ __('sanabel.auth.register') }}</button>

            <a href="{{ route('login') }}" class="block text-center text-sm">
                {{ __('sanabel.auth.have_account') }}
            </a>
        </form>
    </div>
@endsection
