{{-- BN-25, BN-20: what the bundle consists of; one column on a phone, no horizontal scroll. --}}
<section class="mt-6 rounded-card border border-line p-4" data-bundle-parts aria-label="{{ __('bundles.storefront.parts') }}">
    <h2 class="text-lg font-semibold">{{ __('bundles.storefront.parts') }}</h2>
    <ul class="mt-2 divide-y divide-line">
        @foreach ($bundle['rows'] as $row)
            <li class="flex items-center gap-3 py-2" data-bundle-part>
                <div class="h-14 w-14 flex-none overflow-hidden rounded-tile bg-tile">
                    @if ($row['image'])
                        <img src="{{ $row['image']['src'] }}" alt="{{ $row['image']['alt'] }}" width="56" height="56" loading="lazy" class="h-full w-full object-contain">
                    @endif
                </div>
                <div class="min-w-0 flex-1">
                    @if ($row['url'])
                        <a href="{{ $row['url'] }}" class="flex min-h-11 items-center break-words text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary">{{ $row['name'] }}</a>
                    @else
                        <p class="break-words">{{ $row['name'] }}</p>
                    @endif
                    <p class="text-sm text-muted">{{ __('bundles.storefront.part_qty', ['qty' => $row['qty']]) }}@if ($row['price']) · {{ $row['price'] }}@endif</p>{{ isset($row['choice']) ? view('storefront.product.bundle-choice', ['choice' => $row['choice']]) : '' }}
                </div>
            </li>
        @endforeach
    </ul>
    @if ($bundle['benefit'])
        <p class="mt-3 text-sm text-ink-mid" data-bundle-separately>{{ __('bundles.storefront.separately', ['sum' => $bundle['separately']]) }}</p>
        <p class="text-sm font-semibold text-success-ink" data-bundle-benefit>{{ __('bundles.storefront.benefit', ['sum' => $bundle['benefit'], 'percent' => $bundle['percent']]) }}</p>
    @endif
</section>
