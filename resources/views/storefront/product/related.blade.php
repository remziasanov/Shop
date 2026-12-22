{{-- RL-01: the blocks under the description, in this order: «С этим покупают», «Похожие товары», «Вы недавно смотрели». $boughtTogether, $similar: list<ProductView>; $recentlyViewed: the RL-07 switch; $productId. --}}
@include('storefront.partials.related-block', ['cards' => $boughtTogether, 'title' => __('related.types.bought_together'), 'block' => 'bought-together'])
@include('storefront.partials.related-block', ['cards' => $similar, 'title' => __('storefront.product.similar'), 'block' => 'similar'])
@if ($recentlyViewed)
    <span data-rv-current="{{ $productId }}" hidden></span>
    @include('storefront.partials.recently-viewed', ['exclude' => $productId])
@endif
