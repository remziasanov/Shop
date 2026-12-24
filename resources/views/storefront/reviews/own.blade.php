{{-- RV-17, RV-22: an own review with its status and the actions of the author. $review (with photos); $canEdit. --}}
<div class="rounded-card border border-line p-4" data-own-review>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="rounded-btn bg-surface-3 px-2 py-0.5 text-xs font-medium" data-review-status>{{ $review->status->label() }}</span>
        @include('storefront.reviews.stars', ['filled' => $review->rating, 'label' => __('reviews.stars_of', ['rating' => $review->rating])])
    </div>
    @if ($review->status === \App\Enums\ReviewStatus::Rejected || $review->status === \App\Enums\ReviewStatus::Hidden)
        <p class="mt-2 text-sm text-danger-ink">{{ __('reviews.notify.reason', ['reason' => $review->reject_reason]) }}@if ($review->reject_comment) — {{ $review->reject_comment }}@endif</p>
    @endif
    @if ($review->body)
        <p class="mt-2 whitespace-pre-line break-words text-ink-soft">{{ $review->body }}</p>
    @endif
    @if ($review->reply && $review->status === \App\Enums\ReviewStatus::Published)
        <p class="mt-2 text-sm font-semibold">{{ __('reviews.shop_reply', ['shop' => \App\Support\ShopName::get()]) }}</p>
        <p class="whitespace-pre-line break-words text-sm text-ink-soft">{{ $review->reply }}</p>
    @endif
    @if ($canEdit)
        @include('storefront.reviews.edit', ['review' => $review])
    @endif
    <form method="post" action="{{ route('customer.reviews.destroy', $review->id) }}" class="mt-2" onsubmit="return confirm(@js(__('reviews.cabinet.delete_confirm')))">
        @csrf
        <x-account.button variant="secondary" class="text-sm">{{ __('reviews.cabinet.delete') }}</x-account.button>
    </form>
</div>
