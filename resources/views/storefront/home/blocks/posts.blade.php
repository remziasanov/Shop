{{-- «Статьи» block (BL-14). --}}
<section class="mb-8" @if ($title) aria-label="{{ $title }}" @endif>
    @if ($title || $allUrl)
        <div class="mb-3 flex items-baseline justify-between gap-4">
            @if ($title)
                <h2 class="text-xl font-bold md:text-2xl">{{ $title }}</h2>
            @endif
            @if ($allUrl)
                <a href="{{ $allUrl }}" class="ml-auto inline-flex min-h-11 items-center text-sm font-medium text-primary hover:underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ __('blocks.storefront.posts_all') }}</a>
            @endif
        </div>
    @endif
    <ul class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach ($cards as $card)
            <li>@include('storefront.blog.card', ['card' => $card])</li>
        @endforeach
    </ul>
</section>
