{{-- RL-07: the HTML fragment of GET /products/cards. $cards: list<ProductView> in the requested order. --}}
<div data-rv-found="{{ implode(',', array_map(fn ($card) => $card->product->id, $cards)) }}">
    @if ($cards !== [])
        <x-storefront.card-grid :theme="$theme ?? null" kind="similar" :mobile-columns="$mobileColumns ?? 2">
            @foreach ($cards as $card)
                <li>@include('storefront.partials.product-card', ['view' => $card, 'eager' => false])</li>
            @endforeach
        </x-storefront.card-grid>
    @endif
</div>
