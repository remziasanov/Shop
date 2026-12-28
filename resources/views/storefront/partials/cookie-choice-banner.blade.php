{{-- CK-05: the banner with categories. Not modal: the site works without an answer. Without JavaScript the three buttons
     are a plain form and «Настроить» leads to the settings page. The number of the counter is not in the page. --}}
@php
    $counterPage = app(\App\Services\Analytics\MetrikaConfig::class)->pageKind(request(), $__env->hasSection('metrika_address_replaced'));
    $cookieButton = 'inline-flex min-h-11 items-center justify-center rounded-btn border border-primary bg-primary px-4 py-2 text-sm font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary';
@endphp
<div x-data="cookieChoice" x-show="visible" data-cookie-banner data-cookie-choice @if ($counterPage) data-counter-page="{{ $counterPage }}" @endif id="cookie-banner" tabindex="-1" role="region" aria-label="{{ __('seo.cookie.label') }}"
     class="shop-above-nav-flush fixed inset-x-0 bottom-0 z-40 border-t border-line bg-surface p-4 shadow-lg">
    <form method="POST" action="{{ route('cookie-consent', [], false) }}" x-on:submit="submit($event)" class="mx-auto flex max-w-7xl flex-col gap-3">
        @csrf
        <p class="text-sm text-ink-soft">
            {{ $cookieBannerText }}
            @if ($cookiePolicyUrl)
                <a href="{{ $cookiePolicyUrl }}" class="text-primary underline">{{ __('seo.cookie.policy') }}</a>
            @endif
        </p>
        <div x-show="details" x-cloak id="cookie-categories" class="max-h-[35vh] overflow-y-auto">
            @include('storefront.partials.cookie-categories', ['choice' => null, 'withCookies' => false])
        </div>
        <div class="grid gap-2 sm:flex sm:flex-wrap sm:justify-end">
            <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::All->value }}" class="{{ $cookieButton }}">{{ __('cookies.buttons.all') }}</button>
            <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::Necessary->value }}" class="{{ $cookieButton }}">{{ __('cookies.buttons.necessary') }}</button>
            <a href="{{ route('cookie-settings', [], false) }}" x-show="! details" x-on:click.prevent="details = true" aria-controls="cookie-categories" class="{{ $cookieButton }}">{{ __('cookies.buttons.configure') }}</a>
            <button type="submit" name="choice" value="{{ \App\Enums\CookieConsentButton::Save->value }}" x-show="details" x-cloak class="{{ $cookieButton }}">{{ __('cookies.buttons.save') }}</button>
        </div>
    </form>
</div>
