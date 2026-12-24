{{-- AN-02, AN-03: the Yandex Metrika counter. Never inside a cached fragment: it depends on the consent cookie. Before
     the consent only the data element is printed (no address of the counter service in the page); resources/js/analytics.js
     starts the counter on the `shop:consent` event. --}}
@php
    $metrika = app(\App\Services\Analytics\MetrikaConfig::class)->forPage(request(), $__env->hasSection('metrika_address_replaced'));
@endphp
@if ($metrika !== null && ! $__env->hasSection('staff') && ! $__env->hasSection('bare'))
    <div hidden data-metrika data-id="{{ $metrika['id'] }}" data-params="{{ json_encode($metrika['params']) }}" @if ($metrika['ecommerce']) data-ecommerce @endif @unless ($metrika['load']) data-pending @endunless></div>
    {{-- AN-10: the referrer policies keep secret addresses out; should a browser ignore them, the counter does not start on
         a page whose referrer is such an address of this site: a UUID in the path or the query, or the Mini App entry with
         a query. An address of another site does not count. resources/js/analytics.js reads the same flag. --}}
    <script data-secret-referrer>
        window.dataLayer = window.dataLayer || [];
        window.shopSecretReferrer = (function () {
            try {
                var from = new URL(document.referrer);
                var uuid = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}/i;
                var plain = function (part) { try { return decodeURIComponent(part); } catch (e) { return part; } };

                return from.origin === location.origin
                    && (uuid.test(plain(from.pathname)) || uuid.test(plain(from.search)) || (/^\/tg(\/start)?$/.test(from.pathname) && from.search !== ''));
            } catch (e) {
                return false;
            }
        })();
    </script>
    {{-- AN-06: the `add` event of the plain «В корзину» form, flashed once by CartController. Such a page is not kept in the
         HTTP cache («Back» would count the add again): its header cart is a Livewire component, which sends `no-store`. --}}
    @if ($metrika['ecommerce'] && session()->has(\App\Services\Analytics\EcommercePayload::FLASH_ADD))
        <script type="application/json" data-ec="add">{!! session(\App\Services\Analytics\EcommercePayload::FLASH_ADD) !!}</script>
    @endif
    @if ($metrika['load'])
        <script>
            if (!window.shopSecretReferrer) {
            (function (m, e, t, r, i, k, a) {
                m[i] = m[i] || function () { (m[i].a = m[i].a || []).push(arguments); };
                m[i].l = 1 * new Date();
                k = e.createElement(t); a = e.getElementsByTagName(t)[0]; k.async = 1; k.src = r; a.parentNode.insertBefore(k, a);
            })(window, document, 'script', 'https://mc.yandex.ru/metrika/tag.js', 'ym');
            ym({{ $metrika['id'] }}, 'init', {!! json_encode($metrika['params']) !!});
            }
        </script>
        {{-- AN-10: no pixel on «Спасибо», it would carry the real address. --}}
        @unless ($__env->hasSection('metrika_address_replaced'))
            <noscript><div><img src="https://mc.yandex.ru/watch/{{ $metrika['id'] }}" style="position: absolute; left: -9999px;" alt=""></div></noscript>
        @endunless
    @endif
@endif
