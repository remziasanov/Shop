{{-- AX-10: while the cookie banner is shown (it sits at the end of the focus order), a second skip link leads to it. --}}
@if ($cookieBannerShow ?? false)
    <a href="#cookie-banner" class="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-12 focus:z-50 focus:bg-surface focus:p-2" data-cookie-skip>{{ __('a11y.skip_cookie') }}</a>
@endif
