{{-- SF-01, SF-03: the cart counter. AN-10: a page that says `static_cart` («Спасибо») gets it as plain markup, because the
     snapshot of a Livewire component holds the page address, which there contains the UUID of the request. --}}
@if ($__env->hasSection('static_cart'))
    @include($variant === 'bar' ? 'livewire.storefront.mini-cart-bar' : 'livewire.storefront.mini-cart', [
        'count' => app(\App\Services\Cart\CartService::class)->countForRequest(request()),
        'active' => $active ?? false,
    ])
@elseif ($variant === 'bar')
    <livewire:storefront.mini-cart variant="bar" :active="$active ?? false" />
@else
    <livewire:storefront.mini-cart :variant="$variant" />
@endif
