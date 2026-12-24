{{-- RV-22: the review link of a position of a completed request. $item: OrderItem; $reviewMarks: by product id. --}}
@if (isset($reviewMarks[$item->product_id]))
    @php($mark = $reviewMarks[$item->product_id])
    <a href="{{ route('product.show', $mark['slug']) }}#reviews" class="mt-1 block text-sm text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-order-review>{{ __($mark['reviewed'] ? 'reviews.cabinet.your_review' : 'reviews.cabinet.leave') }}</a>
@endif
