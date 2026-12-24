{{-- RV-19: the rating line of a product card, shared by all card variants; from the product columns, no query. Nothing while reviews or the line are off, or without reviews. $product. --}}
{{-- The column first: a listing without reviews reads no setting. --}}
@if ($product->reviews_count > 0 && app(\App\Settings\ReviewSettings::class)->enabled && app(\App\Settings\ReviewSettings::class)->show_rating_in_listings)
    @php($average = \App\Services\Reviews\ReviewRating::format((int) $product->rating_sum, (int) $product->reviews_count))
    <p class="mt-1 flex flex-wrap items-center gap-x-1 text-xs text-ink-mid" data-card-rating>
        @include('storefront.reviews.stars', ['filled' => intdiv(\App\Services\Reviews\ReviewRating::tenths((int) $product->rating_sum, (int) $product->reviews_count) + 5, 10), 'label' => __('reviews.stars_average', ['rating' => $average]), 'class' => 'h-3.5 w-3.5'])
        <span aria-hidden="true">{{ $average }}</span>
        <span>· {{ trans_choice('reviews.count', $product->reviews_count, ['count' => $product->reviews_count]) }}</span>
    </p>
@endif
