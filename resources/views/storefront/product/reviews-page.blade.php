{{-- RV-18: the fragment of further pages: list items and, after them, whether there is a next page. --}}
@foreach ($result['items'] as $item)
    @include('storefront.reviews.item', ['item' => $item])
@endforeach
@if ($result['more'])
    <li hidden data-more></li>
@endif
