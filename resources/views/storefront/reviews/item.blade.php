{{-- RV-16: one published review. $item: a row of ReviewListing (plain array). Text and reply are printed escaped, links stay text. --}}
@php($disk = \Illuminate\Support\Facades\Storage::disk('public'))
<li class="py-4" data-review>
    <div class="flex flex-wrap items-center gap-x-3 gap-y-1">
        <span class="font-semibold" data-review-author>{{ $item['author'] }}</span>
        <time class="text-sm text-muted" datetime="{{ $item['iso'] }}">{{ $item['date'] }}</time>
        @if ($item['verified'])
            <span class="rounded-btn bg-success-wash px-1.5 py-0.5 text-xs font-medium text-success-ink" data-review-verified>{{ __('reviews.verified') }}</span>
        @endif
    </div>
    <div class="mt-1">
        @include('storefront.reviews.stars', ['filled' => $item['rating'], 'label' => __('reviews.stars_of', ['rating' => $item['rating']])])
    </div>
    @if ($item['variant'])
        <p class="mt-1 text-xs text-muted">{{ __('reviews.variant', ['label' => $item['variant']]) }}</p>
    @endif
    @if ($item['body'] !== null)
        @if (mb_strlen($item['body']) > 600)
            <div x-data="{ open: false }">
                <p class="mt-2 whitespace-pre-line break-words text-ink-soft" :class="open ? '' : 'line-clamp-6'">{{ $item['body'] }}</p>
                <button type="button" x-cloak x-show="! open" @click="open = true" class="mt-1 inline-flex min-h-11 items-center text-sm text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('reviews.read_more') }}</button>
            </div>
        @else
            <p class="mt-2 whitespace-pre-line break-words text-ink-soft">{{ $item['body'] }}</p>
        @endif
    @endif
    @if ($item['photos'] !== [])
        <ul class="mt-2 flex flex-wrap gap-2">
            @foreach ($item['photos'] as $photo)
                <li>
                    <button type="button" data-photo="{{ $disk->url($photo['path']) }}" @click="photo = $el.dataset.photo" class="block h-20 w-20 overflow-hidden rounded-tile border border-line bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" aria-label="{{ __('reviews.photo_open') }}">
                        <img src="{{ $disk->url($photo['thumb']) }}" alt="{{ __('reviews.photo_alt') }}" width="80" height="80" loading="lazy" class="h-full w-full object-cover">
                    </button>
                </li>
            @endforeach
        </ul>
    @endif
    @if ($item['reply'] !== null)
        <div class="mt-3 rounded-card border-l-4 border-line-strong bg-surface-2 px-3 py-2" data-review-reply>
            <p class="text-sm font-semibold">{{ __('reviews.shop_reply', ['shop' => \App\Support\ShopName::get()]) }} <span class="font-normal text-muted">{{ $item['reply_date'] }}</span></p>
            <p class="mt-1 whitespace-pre-line break-words text-sm text-ink-soft">{{ $item['reply'] }}</p>
        </div>
    @endif
</li>
