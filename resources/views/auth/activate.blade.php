{{--
    T-442 — the family opens its own account. Nothing of the file is shown
    here: the link proves who sent it, the four digits prove who holds it.
--}}
@extends('layouts.app')
@section('title', __('sanabel.family_activation.title'))
{{-- The token is the secret: a preview card names the site, not this address. --}}
@section('share_url', url('/'))

@section('content')
    <div class="mx-auto max-w-md">
        <div class="mb-6 flex justify-center">
            <x-brand.logo-plate variant="full" :height="140" />
        </div>

        <form method="POST" action="{{ route('family.activate.store', ['token' => $token]) }}" class="card space-y-5" autocomplete="off">
            @csrf

            <div>
                <h1 class="text-xl">{{ __('sanabel.family_activation.title') }}</h1>
                <p class="mt-1 text-sm" style="color: var(--text-muted);">
                    {{ __('sanabel.family_activation.lead') }}
                </p>
            </div>

            <x-form-errors />

            <div>
                <label class="field-label" for="last4">{{ __('sanabel.family_activation.last4') }}</label>
                <input id="last4" type="text" name="last4" inputmode="numeric" pattern="[0-9٠-٩۰-۹]{4}" maxlength="4"
                       class="field" dir="ltr" required autofocus autocomplete="off">
            </div>

            <div>
                <label class="field-label" for="email">{{ __('sanabel.user.email') }}</label>
                <input id="email" type="email" name="email" value="{{ old('email') }}"
                       class="field" dir="ltr" required autocomplete="email">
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

            <button type="submit" class="btn-primary w-full">{{ __('sanabel.family_activation.submit') }}</button>
        </form>
    </div>
@endsection
