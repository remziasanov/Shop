{{-- AN-02, AN-03: the Yandex Metrika counter. Never inside a cached fragment: it depends on the consent cookie. Before
     the consent only the data element is printed (no address of the counter service in the page); resources/js/analytics.js
     starts the counter on the `shop:consent` event. --}}
@php
    $metrika = app(\App\Services\Analytics\MetrikaConfig::class)->forPage(request(), $__env->hasSection('metrika_address_replaced'));
@endphp
@if ($metrika !== null && ! $__env->hasSection('staff') && ! $__env->hasSection('bare'))
    <div hidden data-metrika data-id="{{ $metrika['id'] }}" data-params="{{ json_encode($metrika['params']) }}" @if ($metrika['ecommerce']) data-ecommerce @endif @unless ($metrika['load']) data-pending @endunless></div>
    {{-- AN-10: the referrer policies keep secret addresses out; should a browser ignore them, the counter does not start on
         a page whose referrer holds one (a UUID, the Mini App entry). resources/js/analytics.js asks the same function. --}}
    <script>
        window.dataLayer = window.dataLayer || [];
        window.shopSecretReferrer = /[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}|\/tg(\/start)?\?/i.test(document.referrer);
    </script>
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
