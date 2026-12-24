{{-- BL-08, BL-09: rubric links, article cards and pagination. Cached: no prices, forms or visitor data. --}}
@if ($rubrics !== [])
    <nav aria-label="{{ __('blog.storefront.rubrics_label') }}" class="mb-4">
        <ul class="flex flex-wrap gap-2 text-sm">
            @foreach ([['name' => __('blog.storefront.all_rubrics'), 'url' => route('blog.index', [], false), 'active' => $allActive], ...$rubrics] as $link)
                <li><a href="{{ $link['url'] }}" @if ($link['active']) aria-current="page" @endif class="inline-flex min-h-11 items-center rounded-btn border px-4 focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary {{ $link['active'] ? 'border-primary bg-primary text-on-primary font-semibold' : 'border-line-strong hover:bg-surface-2' }}">{{ $link['name'] }}</a></li>
            @endforeach
        </ul>
    </nav>
@endif
<ul class="grid grid-cols-1 gap-4 sm:grid-cols-2 lg:grid-cols-3">
    @foreach ($cards as $card)
        <li>@include('storefront.blog.card', ['card' => $card, 'heading' => 'h2', 'eager' => $loop->index < 3])</li>
    @endforeach
</ul>
{{ $paginator->links('storefront.partials.pagination') }}
