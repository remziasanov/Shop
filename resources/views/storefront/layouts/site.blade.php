@php
    // TZ 16: cached fragments (the home blocks) never depend on the visitor's cookie (AG-07). The layout itself is not
    // cached, so a visitor whose shop_age cookie already confirms the level gets the page without the overlay and with
    // html[data-age-ok] set here; the inline script does the same in the browser, which keeps a no-JavaScript visitor
    // from being asked again on every page.
    $ageGate = app(\App\Services\Age\AgeGate::class);
    $ageOn = $ageGate->enabled();
    $ageStaff = $ageOn && \App\Http\Middleware\StorefrontOpen::isActiveStaff(request()->user());
    $ageCookie = $ageOn && ! $ageStaff ? $ageGate->confirmedAge(request()) : 0;
@endphp
<!DOCTYPE html>
<html lang="ru" @isset($theme) {!! $theme->htmlAttributes() !!} @endisset @if ($wishlistMode ?? null) data-wl="{{ $wishlistMode }}" @endif @if ($wishlistOwner ?? null) data-wl-owner="{{ $wishlistOwner }}" @endif @if ($ageOn) data-age-on @if ($ageGate->showBadge()) data-age-badge @endif @if ($ageStaff) data-age-ok="18" @elseif ($ageCookie > 0) data-age-ok="{{ $ageCookie }}" @endif @endif>
<head>
    <meta charset="utf-8">
    {{-- AN-10: what must run before every counter, the hand-pasted ones included (SF-84): «Спасибо» replaces its address. --}}
    @yield('head_first')
    <meta name="viewport" content="width=device-width, initial-scale=1, viewport-fit=cover">
    @if ($ageOn)
        {{-- AG-07: the answer lives in the shop_age cookie; this sets html[data-age-ok] before the first paint. --}}
        <script>try{var m=document.cookie.match(/(?:^|; )shop_age=(16|18)/),d=document.documentElement;if(m&&!d.hasAttribute('data-age-ok')){d.setAttribute('data-age-ok',m[1])}}catch(e){}</script>
    @endif
    @php
        $headStack = $__env->yieldPushContent('head');
        $seo ??= app(\App\Services\Seo\SeoBuilder::class)->fallback(
            trim($__env->yieldContent('title')),
            trim($__env->yieldContent('meta_description')),
            isset($breadcrumbs) && is_array($breadcrumbs) ? $breadcrumbs : null,
        );
        // Views that still push their own canonical / robots tags keep them (no duplicates).
        if (str_contains($headStack, 'rel="canonical"')) {
            $seo = $seo->withoutCanonical();
        }
        if (str_contains($headStack, 'name="robots"')) {
            $seo = $seo->withoutRobots();
        }
    @endphp
    @include('storefront.partials.seo-head', ['seo' => $seo])
    <link rel="icon" href="{{ $shopFaviconUrl ?: asset('favicon.ico') }}">
    @include('storefront.partials.pwa-head')
    {!! $headStack !!}
    {{-- TH-05: the :root tokens (theme + overrides) and the @font-face rules. Defaults live in resources/css/app.css, so the page still renders if the partial is absent. --}}
    @includeIf('storefront.partials.theme-head')
    @vite(['resources/css/app.css', 'resources/js/app.js'])
    @include('shared.livewire-reload-guard')
    @livewireStyles
</head>
{{-- MB-03: a page may drop the bottom bar (@section('no_bottom_nav')); MB-04, MB-08: a page with a sticky bar says so (@section('sticky_bar')). --}}
@php($noBottomNav = $__env->hasSection('no_bottom_nav'))
<body class="flex min-h-screen flex-col overflow-x-clip bg-bg pb-[var(--shop-nav-total)] text-ink antialiased md:pb-0" @if ($noBottomNav) data-nav="off" @endif @if ($__env->hasSection('sticky_bar')) data-sticky @endif>
    <a href="#content" class="sr-only focus:not-sr-only focus:absolute focus:left-2 focus:top-2 focus:z-50 focus:bg-surface focus:p-2">{{ __('storefront.skip_to_content') }}</a>
    @include('storefront.partials.cookie-skip')

    @include('storefront.partials.metrika')

    @if ($previewGroup ?? null)
        {{-- CG-18: a staff member looks at the storefront as a customer group. --}}
        <div class="bg-warn-wash-2 px-4 py-2 text-center text-sm text-warn-ink" role="status">
            {{ __('customer_groups.storefront.preview_banner', ['group' => $previewGroup]) }}
            <form method="POST" action="{{ route('viewer.preview.exit') }}" class="ml-2 inline">
                @csrf
                <button type="submit" class="font-semibold underline">{{ __('customer_groups.storefront.preview_exit') }}</button>
            </form>
        </div>
    @endif

    @includeIf('storefront.partials.theme-preview-bar')
    @include('storefront.partials.header')
    @include('storefront.partials.standalone-back')

    <main id="content" class="mx-auto w-full max-w-7xl flex-1 px-4 py-6{{ \App\Services\Analytics\MetrikaConfig::hidesContent(request()) ? ' ym-hide-content ym-disable-keys' : '' }}">
        {{-- PM-22: a promo link that leads nowhere. --}}
        @if (session('promo_link_notice'))
            <p role="status" class="mb-4 rounded-card border border-warn-line bg-warn-wash p-3 text-warn-ink" data-promo-link-notice>{{ session('promo_link_notice') }}</p>
        @endif
<?php if (($buyingAs ?? null) !== null && request()->routeIs('account', 'customer.*', 'checkout')) { ?>
@include('storefront.partials.buying-as')
<?php } ?>
        @yield('content')
    </main>

    @include('storefront.partials.footer')
    @unless ($noBottomNav)
        @include('storefront.partials.bottom-bar')
    @endunless
    @if ($cartEnabled)
        @include('storefront.partials.cart-toast')
    @endif

    @if ($wishlistEnabled ?? false)
        @include('storefront.partials.wishlist-toast')
    @endif

    @include('storefront.partials.cookie-banner')
    @if ($ageOn && ! $ageStaff)
        @include('storefront.partials.age-gate', ['gate' => $ageGate])
    @endif

    @include('storefront.partials.install-hint')
    @include('storefront.partials.announcer')

    @livewireScripts
    {!! app(\App\Services\Seo\SeoCounters::class)->bodyCode() !!}
</body>
</html>
