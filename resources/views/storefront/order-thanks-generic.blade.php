@extends('storefront.layouts.app')

@section('title', __('storefront_sales.thanks.title'))

@push('head')
    <meta name="robots" content="noindex, nofollow">
@endpush

@section('content')
    <div class="mx-auto max-w-2xl" data-thanks-generic>
        <h1 class="text-2xl font-bold md:text-3xl">{{ __('analytics.thanks.title') }}</h1>
        <p class="mt-4 text-ink-soft">{{ __('analytics.thanks.text') }}</p>
        <a href="{{ route('catalog.index') }}" class="mt-6 inline-block rounded-btn bg-primary px-6 py-3 font-medium text-on-primary hover:opacity-90 focus-visible:outline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-primary">{{ __('storefront_sales.thanks.to_catalog') }}</a>
    </div>
@endsection
