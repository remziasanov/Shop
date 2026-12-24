{{-- RV-04: the signed page of an order: names and photos of its products only, nothing else about the order. --}}
@extends('storefront.layouts.app')

@push('head')
    <meta name="referrer" content="no-referrer">
@endpush

@section('content')
    <div class="mx-auto w-full max-w-2xl py-6">
        <h1 class="text-2xl font-bold md:text-3xl">{{ __('reviews.order.title') }}</h1>
        <div class="mt-4"><x-account.errors /></div>
        @if (session('review_status'))
            <p class="mb-4 rounded-btn border border-success-line bg-success-wash px-3 py-2 text-sm text-success-deep" role="status">{{ session('review_status') }}</p>
        @endif
        @if ($products->isEmpty())
            <p class="text-muted">{{ __('reviews.order.empty') }}</p>
        @endif
        <ul class="space-y-6">
            @foreach ($products as $product)
                <li class="rounded-card border border-line p-4" data-order-product>
                    <div class="mb-3 flex items-center gap-3">
                        @if ($product->mainImage)
                            <img src="{{ $product->mainImage->urlSmall() }}" alt="" width="64" height="64" loading="lazy" class="h-16 w-16 rounded-tile object-cover">
                        @endif
                        <h2 class="min-w-0 break-words font-semibold">{{ $product->name }}</h2>
                    </div>
                    @if (in_array($product->id, $open, true))
                        @include('storefront.reviews.form', ['action' => $action, 'prefix' => 'p'.$product->id, 'guest' => false, 'phoneAllowed' => false, 'productId' => $product->id])
                    @else
                        <p class="text-sm text-muted">{{ __('reviews.order.done') }}</p>
                    @endif
                </li>
            @endforeach
        </ul>
    </div>
@endsection
