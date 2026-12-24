{{-- DS-16: the automatic discounts that concern this product. --}}
@if (($discountHints ?? []) !== [])
    <ul class="mt-2 space-y-1 text-sm text-success-ink" data-discount-hints>
        @foreach ($discountHints as $hint)
            <li><span class="font-semibold">{{ $hint['name'] }}:</span> {{ $hint['text'] }}</li>
        @endforeach
    </ul>
@endif
