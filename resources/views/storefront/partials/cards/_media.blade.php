{{-- Photo tile of a card (shared by C1…C6). $view: ProductView; $eager; $mediaClass: shape/size classes of the tile; $sizes: img sizes override; $tileIndex: position (hook `data-tile-index`). Age blur and badge: the `age-media` classes, decided in CSS (AG). The heart (WL-01) sits in the top right corner as a sibling of the link (no button inside a link). --}}
@php($product = $view->product)
<div class="relative">
    <a href="{{ $view->url }}" class="age-media relative block overflow-hidden {{ $mediaClass }} bg-tile focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" tabindex="-1" aria-hidden="true" data-tile data-tile-index="{{ $tileIndex ?? 0 }}">
        @if ($view->image)
            <img src="{{ $view->image['src'] }}" srcset="{{ $view->image['srcset'] }}" sizes="{{ $sizes ?? '(min-width: 1280px) 20vw, (min-width: 768px) 30vw, '.(($mobileColumns ?? 2) === 1 ? 'calc(100vw - 2rem)' : 'min(400px, calc(50vw - 1.5rem))') }}"
                 width="{{ $view->image['width'] }}" height="{{ $view->image['height'] }}" alt="{{ $view->image['alt'] }}" @if (! ($eager ?? false)) loading="lazy" @endif decoding="async"
                 class="age-media-img h-full w-full object-contain">
        @else
            @include('storefront.partials.image-placeholder', ['url' => $view->placeholderUrl, 'alt' => $product->name])
        @endif
        @if ($view->age)
            <span class="age-badge">{{ $view->age->badge() }}</span>
        @endif
    </a>
    @if ($wishlistEnabled ?? false)
        @include('storefront.partials.wishlist-button', ['productId' => $product->id, 'name' => $product->name, 'compact' => $compactHeart ?? false, 'inline' => false])
    @endif
</div>
