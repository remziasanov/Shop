{{-- «Подборки» block (PB-03): tiles with the number of products. --}}
<section class="mb-8" @if ($title) aria-label="{{ $title }}" @endif>
    @if ($title || $allUrl)
        <div class="mb-3 flex items-baseline justify-between gap-4">
            @if ($title)
                <h2 class="text-xl font-bold md:text-2xl">{{ $title }}</h2>
            @endif
            @if ($allUrl)
                <a href="{{ $allUrl }}" class="ml-auto inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('blocks.storefront.collections_all') }}</a>
            @endif
        </div>
    @endif
    <ul class="grid grid-cols-2 gap-4 lg:grid-cols-4">
        @foreach ($tiles as $tile)
            <li>
                <a href="{{ $tile->url }}" class="flex h-full flex-col overflow-hidden rounded-card border border-line bg-surface hover:bg-surface-2 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">
                    @if ($tile->image)
                        <img src="{{ $tile->image }}" alt="" class="aspect-square w-full object-cover" loading="lazy" decoding="async">
                    @else
                        <span class="block aspect-square bg-surface-2" aria-hidden="true"></span>
                    @endif
                    <span class="p-3">
                        <span class="block break-words font-medium">{{ $tile->name }}</span>
                        <span class="block text-sm text-muted">{{ trans_choice('blocks.storefront.products_count', $tile->count) }}</span>
                    </span>
                </a>
            </li>
        @endforeach
    </ul>
</section>
