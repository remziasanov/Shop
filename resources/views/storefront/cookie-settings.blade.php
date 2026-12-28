{{-- CK-07: the settings of the cookie choice; only in the mode with categories, never indexed or cached. --}}
@extends('storefront.layouts.app')

@section('title', __('cookies.page.title'))

@push('head')
    <meta name="robots" content="noindex,nofollow">
@endpush

@section('content')
    @php($cookieButton = 'inline-flex min-h-11 items-center justify-center rounded-btn border border-primary bg-primary px-4 py-2 text-sm font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary')
    <div class="mx-auto w-full max-w-3xl py-2" data-cookie-settings>
        <h1 class="text-2xl font-bold">{{ __('cookies.page.title') }}</h1>
        @if (session('cookie_saved'))
            <p role="status" class="mt-3 rounded-card border border-success-line bg-success-wash p-3 text-success-deep" data-cookie-saved>{{ __('cookies.page.saved') }}</p>
        @endif
        <p class="mt-3 text-sm text-ink-soft" data-cookie-current>
            @if ($choice === null)
                {{ __('cookies.page.undecided') }}
            @else
                {{ __('cookies.page.current', ['analytics' => __('cookies.page.'.($choice->analytics ? 'on' : 'off')), 'marketing' => __('cookies.page.'.($choice->marketing ? 'on' : 'off'))]) }}
                @if ($expiresAt)
                    {{ __('cookies.page.expires', ['date' => $expiresAt->format('d.m.Y')]) }}
                @endif
            @endif
        </p>
        @if ($policyUrl)
            <p class="mt-1 text-sm"><a href="{{ $policyUrl }}" class="text-primary underline">{{ __('seo.cookie.policy') }}</a></p>
        @endif
        <form method="POST" action="{{ route('cookie-consent.page', [], false) }}" class="mt-4 space-y-4">
            @csrf
            @include('storefront.partials.cookie-categories', ['choice' => $choice, 'withCookies' => true])
            <div class="grid gap-2 sm:flex sm:flex-wrap">
                <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::Save->value }}" class="{{ $cookieButton }}">{{ __('cookies.buttons.save') }}</button>
                <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::All->value }}" class="{{ $cookieButton }}">{{ __('cookies.buttons.all') }}</button>
                <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::Necessary->value }}" class="{{ $cookieButton }}">{{ __('cookies.buttons.necessary') }}</button>
            </div>
        </form>
    </div>
@endsection
