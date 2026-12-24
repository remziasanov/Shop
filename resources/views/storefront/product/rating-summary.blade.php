{{-- RV-16: stars and the number of reviews under the name, a link to the block. $product. --}}
@if ($product->reviews_count > 0 && app(\App\Settings\ReviewSettings::class)->enabled && app(\App\Services\Reviews\ReviewEligibility::class)->ageConfirmed($product, request()))
    @php($average = \App\Services\Reviews\ReviewRating::format((int) $product->rating_sum, (int) $product->reviews_count))
    <p class="mt-2 text-sm">
        <a href="#reviews" class="inline-flex min-h-11 items-center gap-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-rating-link>
            @include('storefront.reviews.stars', ['filled' => intdiv(\App\Services\Reviews\ReviewRating::tenths((int) $product->rating_sum, (int) $product->reviews_count) + 5, 10), 'label' => __('reviews.stars_average', ['rating' => $average])])
            <span aria-hidden="true">{{ $average }}</span>
            <span class="text-primary underline">{{ trans_choice('reviews.count', $product->reviews_count, ['count' => $product->reviews_count]) }}</span>
        </a>
    </p>
@endif
