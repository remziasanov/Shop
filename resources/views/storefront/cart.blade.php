@extends('storefront.layouts.app')

@section('title', __('storefront_sales.cart.title'))

{{-- MB-08: sticky total and checkout button on a phone. --}}
@section('sticky_bar', '1')

@push('head')
    <meta name="robots" content="noindex, follow">
@endpush

@section('content')
    <h1 class="mb-6 text-2xl font-bold md:text-3xl">{{ __('storefront_sales.cart.title') }}</h1>
<?php if ($quickOrderLink ?? false): ?>
        <p class="mb-4"><a href="{{ route('quick-order') }}" class="inline-flex min-h-11 items-center text-primary underline focus-visible:outline focus-visible:outline-2 focus-visible:outline-primary" data-quick-order-link>{{ __('b2b.quick.title') }}</a></p>
<?php endif; ?>
    <livewire:storefront.cart-page />
    {{-- RL-07: outside the Livewire component, so it is fetched once. --}}
    @if (app(\App\Settings\CatalogSettings::class)->recently_viewed_enabled)
        @include('storefront.partials.recently-viewed', ['exclude' => null])
    @endif
@endsection
