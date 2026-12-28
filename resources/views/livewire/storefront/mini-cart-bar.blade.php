<li>
    <a href="{{ route('cart') }}" class="relative flex flex-col items-center justify-center gap-0.5 px-1 py-1.5 text-xs hover:text-primary focus-visible:outline focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-primary {{ $active ? 'font-semibold text-primary' : 'text-ink-soft' }}"
       aria-label="{{ __('storefront_sales.mini_cart.label_count', ['count' => $count]) }}" @if ($active) aria-current="page" @endif data-bar-item="cart">
        <svg class="h-6 w-6" fill="none" viewBox="0 0 24 24" stroke="currentColor" stroke-width="2" aria-hidden="true"><path stroke-linecap="round" stroke-linejoin="round" d="M3 3h2l.4 2M7 13h10l3-8H5.4M7 13L5.4 5M7 13l-2 4h13M9 21a1 1 0 100-2 1 1 0 000 2zm9 0a1 1 0 100-2 1 1 0 000 2z"/></svg>
        <span aria-hidden="true">{{ __('storefront.bottom_bar.cart') }}</span>
        <span data-cart-count data-announce-change="{{ __('a11y.announce.cart_count') }}" class="absolute right-1/4 top-0.5 min-w-5 rounded-full bg-accent px-1 text-center text-xs font-semibold leading-5 text-on-accent {{ $count > 0 ? '' : 'hidden' }}" aria-hidden="true">{{ $count }}</span>
    </a>
</li>
